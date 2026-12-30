'use strict';
/* Lecteur direct : WebRTC en priorité (média direct vers go2rtc, port 8555 via LAN/Tailscale), repli automatique en MSE
   sur 443 (WebSocket via Nginx). Signalisation : WebSocket /_s/ws?src=camN_(main|sub), contrôlée par auth_request.
   Réseau qui BLOQUE les WebSocket (logement loué, pare-feu d'entreprise, proxy filtrant) : constaté à l'échec d'ouverture, mémorisé 10 min, puis
   - WebRTC avec signalisation par simple requête HTTP POST (/_s/webrtc), si le port média 8555 est joignable ;
   - sinon MP4 fragmenté en flux HTTP continu sur 443 (/_s/mp4, lu par fetch puis injecté dans MSE comme le ferait la WebSocket) : ni WebSocket ni WebRTC. */
(function () {
  const RTC_FAIL_KEY = 'nvr.rtcFailUntil';
  const WS_FAIL_KEY = 'nvr.wsFailUntil';
  const WS_OPEN_TIMEOUT_MS = 5000;  // une connexion WebSocket qui ne s'ouvre pas en 5 s est considérée comme bloquée (pare-feu qui jette en silence)
  const WS_FAIL_MINUTES = 10;
  const SIGNAL_TIMEOUT_MS = 12000; // réponse du serveur (inclut l'ouverture du flux caméra à froid : plusieurs secondes possibles)
  const ICE_TIMEOUT_MS = 6000;     // après la réponse : le média doit s'établir (sinon le réseau n'atteint pas le port 8555)
  const CODECS = ['avc1.640029', 'avc1.64002A', 'avc1.640033', 'hvc1.1.6.L153.B0', 'mp4a.40.2', 'mp4a.40.5', 'flac', 'opus'];
  const MS = window.ManagedMediaSource || window.MediaSource;

  const wsUrl = (src) => (location.protocol === 'https:' ? 'wss://' : 'ws://') + location.host + '/_s/ws?src=' + encodeURIComponent(src);
  const supportedCodecs = () => (MS ? CODECS.filter((c) => MS.isTypeSupported('video/mp4; codecs="' + c + '"')).join(',') : '');
  const rtcAllowed = () => !!window.RTCPeerConnection && Number(sessionStorage.getItem(RTC_FAIL_KEY) || 0) < Date.now();
  const wsAllowed = () => !!window.WebSocket && Number(sessionStorage.getItem(WS_FAIL_KEY) || 0) < Date.now();
  const markWsBlocked = () => { try { sessionStorage.setItem(WS_FAIL_KEY, String(Date.now() + WS_FAIL_MINUTES * 60 * 1000)); } catch (e) { /* stockage refusé : on réessaiera */ } };
  const mp4Url = (src, h265) => '/_s/mp4?src=' + encodeURIComponent(src) + (h265 ? '&h265=1' : '') + '&t=' + Date.now();
  /** Attend la fin de la collecte des candidats ICE (signalisation HTTP : pas de « trickle »), au plus `ms`. */
  const gathered = (pc, ms) => new Promise((resolve) => {
    if (pc.iceGatheringState === 'complete') { resolve(); return; }
    const done = () => { pc.removeEventListener('icegatheringstatechange', on); clearTimeout(t); resolve(); };
    const on = () => { if (pc.iceGatheringState === 'complete') done(); };
    const t = setTimeout(done, ms);
    pc.addEventListener('icegatheringstatechange', on);
  });

  class LivePlayer {
    /** @param onState function(state, detail) — 'connecting' | 'webrtc' | 'mse' | 'offline' */
    constructor(video, camId, kind, onState) {
      this.video = video; this.src = 'cam' + camId + '_' + kind; this.onState = onState || (() => {});
      this.stopped = true; this.attempt = 0; this.mode = null;
      this.audio = false; this.onAudio = null;       // le flux a-t-il du son ? (bouton haut-parleur) ; rappel(a_du_son)
    }

    /** Le son est coupé par défaut (les navigateurs l'exigent) : `setMuted(false)` doit venir d'un geste de l'utilisateur (clic). */
    setMuted(m) { this.video.muted = !!m; if (!m) this.video.play().catch(() => {}); }

    _setAudio(a) { a = !!a; if (a !== this.audio) { this.audio = a; if (this.onAudio) { try { this.onAudio(a); } catch (e) { /* l'interface ne doit pas gêner le flux */ } } } }

    start() { this.stopped = false; this.attempt = 0; this._connect(); }

    stop() { this.stopped = true; this._cleanup(); this.video.pause(); this.video.removeAttribute('src'); this.video.srcObject = null; }

    _state(s, d) { this.mode = s; this.onState(s, d); }

    _cleanup() {
      clearTimeout(this._retry); clearTimeout(this._rtcTimer); clearTimeout(this._wsTimer); clearInterval(this._watch); clearInterval(this._frameTimer);
      if (this._abort) { this._abort.abort(); this._abort = null; }
      if (this.ws) { this.ws.onopen = this.ws.onmessage = this.ws.onclose = this.ws.onerror = null; try { this.ws.close(); } catch (e) { /* déjà fermé */ } this.ws = null; }
      if (this.pc) { this.pc.ontrack = this.pc.onicecandidate = this.pc.onconnectionstatechange = null; try { this.pc.close(); } catch (e) { /* idem */ } this.pc = null; }
      this.ms = null; this.sb = null; this.queue = [];
      this._setAudio(false);
    }

    _connect() {
      if (this.stopped) return;
      this._cleanup();
      this._state('connecting');
      if (!wsAllowed()) { if (rtcAllowed()) this._startRtc(true); else this._startMse('', true); return; }   // WebSocket bloqué sur ce réseau : chemins sans WebSocket
      if (rtcAllowed()) this._startRtc(false); else this._startMse();
    }

    _scheduleRetry(why) {
      if (this.stopped) return;
      this._cleanup();
      this._state('offline', why);
      const delay = Math.min(15000, 1000 * Math.pow(2, this.attempt++));
      this._retry = setTimeout(() => this._connect(), delay);
    }

    // --- WebRTC ---------------------------------------------------------------------------------------
    _startRtc(http) {
      const pc = new RTCPeerConnection({ iceServers: [] });
      const ws = http ? null : new WebSocket(wsUrl(this.src));
      this.pc = pc; this.ws = ws;
      let connected = false, answered = false, wsOpened = false;
      // Repli en MSE. On ne mémorise « WebRTC impossible » (5 min) que si la signalisation a abouti mais que le média n'a pas pu s'établir :
      // c'est le signe d'un réseau qui n'atteint pas le port média. Un simple retard de démarrage ou une erreur de signalisation n'interdit rien.
      const failRtc = (why, blame, minutes) => {
        if (this.stopped) return;
        if (connected) { this._scheduleRetry(why); return; }
        // La WebSocket ne s'est jamais ouverte : le réseau les bloque. On le mémorise et on repart par les chemins sans WebSocket (rien n'est reproché à WebRTC).
        if (!http && !wsOpened) { markWsBlocked(); this._cleanup(); this._connect(); return; }
        if (blame) sessionStorage.setItem(RTC_FAIL_KEY, String(Date.now() + (minutes || 5) * 60 * 1000));
        this._cleanup();
        this._startMse(why, http);
      };
      // « Connecté » ne veut pas dire « image » : sur certains réseaux / téléphones le média s'établit mais aucune image n'est décodée (codec refusé par le navigateur, flux vide) →
      // écran NOIR. On contrôle donc les images réellement décodées ; sans image après 6 s, repli automatique en MSE (et WebRTC mis de côté 60 min sur cet appareil).
      const watchFrames = () => {
        let tries = 0;
        clearInterval(this._frameTimer);
        this._frameTimer = setInterval(async () => {
          if (this.stopped || this.pc !== pc) { clearInterval(this._frameTimer); return; }
          tries++;
          let frames = 0, codec = '';
          try {
            (await pc.getStats()).forEach((r) => {
              if (r.type === 'inbound-rtp' && (r.kind === 'video' || r.mediaType === 'video')) frames = Math.max(frames, r.framesDecoded || 0);
              if (r.type === 'codec' && /video/i.test(r.mimeType || '')) codec = r.mimeType + (r.sdpFmtpLine ? ' ' + r.sdpFmtpLine : '');
            });
          } catch (e) { /* statistiques indisponibles : on se fie à la taille de l'image */ }
          this.video.dataset.rtcCodec = codec;
          if (frames > 0 || this.video.videoWidth > 0) { clearInterval(this._frameTimer); this.video.dataset.rtc = 'ok'; return; }
          if (tries >= 6) {
            clearInterval(this._frameTimer); this.video.dataset.rtc = 'noframes';
            connected = false;
            failRtc('WebRTC connecté mais aucune image décodée' + (codec ? ' (' + codec.slice(0, 60) + ')' : '') + ' : repli en MSE', true, 60);
          }
        }, 1000);
      };
      this._rtcTimer = setTimeout(() => failRtc('pas de réponse du serveur en ' + SIGNAL_TIMEOUT_MS / 1000 + ' s', false), SIGNAL_TIMEOUT_MS);
      if (!http) this._wsTimer = setTimeout(() => { if (!wsOpened) failRtc('WebSocket non ouverte en ' + WS_OPEN_TIMEOUT_MS / 1000 + ' s', false); }, WS_OPEN_TIMEOUT_MS);
      pc.addTransceiver('video', { direction: 'recvonly' });
      try {                                                                                  // le son de la caméra (G.711 sur une Tapo) : demandé, G.711 en premier pour éviter toute conversion côté serveur
        const at = pc.addTransceiver('audio', { direction: 'recvonly' });
        const caps = window.RTCRtpReceiver && RTCRtpReceiver.getCapabilities && RTCRtpReceiver.getCapabilities('audio');
        if (caps && at.setCodecPreferences) { const rank = (c) => (/pcma/i.test(c.mimeType) ? 0 : /pcmu/i.test(c.mimeType) ? 1 : 2); at.setCodecPreferences(caps.codecs.slice().sort((a, b) => rank(a) - rank(b))); }
      } catch (e) { /* navigateur sans cette fonction : vidéo seule, comme avant */ }
      pc.ontrack = (e) => { this.video.srcObject = e.streams[0]; this.video.play().catch(() => {}); if (e.track && e.track.kind === 'audio') this._setAudio(true); };
      pc.onicecandidate = (e) => { if (e.candidate && ws && ws.readyState === 1) ws.send(JSON.stringify({ type: 'webrtc/candidate', value: e.candidate.candidate })); };
      pc.onconnectionstatechange = () => {
        if (pc.connectionState === 'connected') { connected = true; clearTimeout(this._rtcTimer); this.attempt = 0; this._state('webrtc'); this._watchFrozen(); watchFrames(); }
        else if (pc.connectionState === 'failed') failRtc('média injoignable (port 8555 inaccessible depuis ce réseau)', true);
        else if (pc.connectionState === 'closed' || (pc.connectionState === 'disconnected' && connected)) failRtc('connexion perdue', false);
      };
      if (http) {
        // Signalisation sans WebSocket : l'offre complète (candidats inclus) part en POST, la réponse complète revient dans le corps (norme WHEP).
        (async () => {
          try {
            const o = await pc.createOffer(); await pc.setLocalDescription(o); await gathered(pc, 2500);
            const abort = new AbortController(); this._abort = abort;
            const r = await fetch('/_s/webrtc?src=' + encodeURIComponent(this.src), { method: 'POST', headers: { 'Content-Type': 'application/sdp' }, body: pc.localDescription.sdp, credentials: 'same-origin', signal: abort.signal });
            if (this.stopped || this.pc !== pc) return;
            if (!r.ok) { failRtc('signalisation HTTP refusée (' + r.status + ')', false); return; }
            await pc.setRemoteDescription({ type: 'answer', sdp: await r.text() });
            answered = true; clearTimeout(this._rtcTimer);
            this._rtcTimer = setTimeout(() => failRtc('média non établi en ' + ICE_TIMEOUT_MS / 1000 + ' s (port 8555 inaccessible depuis ce réseau)', true), ICE_TIMEOUT_MS);
          } catch (e) { if (!this.stopped && this.pc === pc && e.name !== 'AbortError') failRtc('signalisation HTTP en erreur', false); }
        })();
        return;
      }
      ws.onopen = async () => {
        wsOpened = true; clearTimeout(this._wsTimer);
        try { const o = await pc.createOffer(); await pc.setLocalDescription(o); ws.send(JSON.stringify({ type: 'webrtc/offer', value: o.sdp })); } catch (e) { failRtc('offre refusée par le navigateur', false); }
      };
      ws.onmessage = async (m) => {
        let d; try { d = JSON.parse(m.data); } catch (e) { return; }
        try {
          if (d.type === 'webrtc/answer') {
            await pc.setRemoteDescription({ type: 'answer', sdp: d.value });
            if (!answered) {
              answered = true; clearTimeout(this._rtcTimer);
              this._rtcTimer = setTimeout(() => failRtc('média non établi en ' + ICE_TIMEOUT_MS / 1000 + ' s (port 8555 inaccessible depuis ce réseau)', true), ICE_TIMEOUT_MS);
            }
          } else if (d.type === 'webrtc/candidate') await pc.addIceCandidate({ candidate: d.value, sdpMid: '0' });
          else if (d.type === 'error') failRtc('erreur du serveur : ' + String(d.value || '').slice(0, 60), false);
        } catch (e) { /* candidat tardif ou invalide : ignoré */ }
      };
      ws.onclose = () => failRtc('signalisation fermée avant la réponse (session ou droits ?)', false);
      ws.onerror = () => failRtc('signalisation en erreur', false);
    }

    // --- MSE ------------------------------------------------------------------------------------------
    _startMse(why, http) {
      this._why = why || (http ? 'WebSocket bloquée sur ce réseau : lecture HTTP' : (rtcAllowed() ? '' : 'WebRTC indisponible depuis ce réseau (mémorisé 5 min)'));
      if (!MS) { this._scheduleRetry('MSE indisponible'); return; }
      const ms = new MS(); const v = this.video;
      this.ms = ms; this.queue = [];
      // IMPORTANT : si WebRTC s'était connecté, la vidéo garde son flux (srcObject), qui l'emporte sur `src` : le MSE ne s'ouvrirait jamais → écran noir. On détache d'abord.
      if (v.srcObject) v.srcObject = null;
      v.removeAttribute('src');
      if (window.ManagedMediaSource && ms instanceof window.ManagedMediaSource) { v.disableRemotePlayback = true; v.srcObject = ms; } else { v.src = URL.createObjectURL(ms); }
      const pump = () => {
        const sb = this.sb;
        if (!sb || sb.updating || !this.queue.length) return;
        try { sb.appendBuffer(this.queue.shift()); } catch (e) { this._trim(true); }
      };
      if (http) { this._mseOverHttp(ms, v, pump); return; }
      const ws = new WebSocket(wsUrl(this.src)); ws.binaryType = 'arraybuffer'; this.ws = ws;
      let opened = false, gotData = false, wsOpened = false;
      const blocked = () => { if (wsOpened || this.stopped) return false; markWsBlocked(); this._cleanup(); this._startMse('WebSocket bloquée sur ce réseau : lecture HTTP', true); return true; };
      this._wsTimer = setTimeout(() => { if (!wsOpened) { clearTimeout(guard); blocked(); } }, WS_OPEN_TIMEOUT_MS);
      const guard = setTimeout(() => { if (!gotData) this._scheduleRetry('aucune donnée'); }, 8000);
      const open = () => { if (opened || ws.readyState !== 1 || ms.readyState !== 'open') return; opened = true; ws.send(JSON.stringify({ type: 'mse', value: supportedCodecs() })); };
      ms.addEventListener('sourceopen', open); ws.onopen = () => { wsOpened = true; clearTimeout(this._wsTimer); open(); };
      ws.onmessage = (m) => {
        if (typeof m.data === 'string') {
          let d; try { d = JSON.parse(m.data); } catch (e) { return; }
          if (d.type === 'mse' && !this.sb) {
            this._setAudio(/mp4a|opus|flac|ac-3/i.test(String(d.value)));
            try { this.sb = ms.addSourceBuffer(d.value); this.sb.mode = 'segments'; this.sb.addEventListener('updateend', () => { this._trim(false); pump(); }); } catch (e) { this._scheduleRetry('format non pris en charge'); }
          } else if (d.type === 'error') this._scheduleRetry('erreur serveur');
          return;
        }
        gotData = true; clearTimeout(guard);
        this.queue.push(m.data); pump();
        if (this.mode !== 'mse') { this._state('mse', this._why); this._watchFrozen(); v.play().catch(() => {}); }
      };
      ws.onclose = () => { clearTimeout(guard); if (!blocked()) this._scheduleRetry('flux fermé'); };
      ws.onerror = () => { clearTimeout(guard); if (!blocked()) this._scheduleRetry('flux en erreur'); };
    }

    /** MSE alimenté par un flux HTTP continu (fetch) au lieu d'une WebSocket : même tampon, mêmes contrôles ; aucune WebSocket n'est ouverte. */
    _mseOverHttp(ms, v, pump) {
      const abort = new AbortController(); this._abort = abort;
      const h265 = !!MS && MS.isTypeSupported('video/mp4; codecs="hvc1.1.6.L153.B0"');
      let started = false, gotData = false;
      const guard = setTimeout(() => { if (!gotData) this._scheduleRetry('aucune donnée (HTTP)'); }, 12000);
      abort.signal.addEventListener('abort', () => clearTimeout(guard));
      const run = async () => {
        if (started) return; started = true;
        try {
          const r = await fetch(mp4Url(this.src, h265), { credentials: 'same-origin', cache: 'no-store', signal: abort.signal });
          if (!r.ok || !r.body) { this._scheduleRetry('flux HTTP refusé (' + r.status + ')'); return; }
          this._setAudio(/mp4a|opus|flac|ac-3/i.test(r.headers.get('Content-Type') || ''));
          try { this.sb = ms.addSourceBuffer(r.headers.get('Content-Type') || 'video/mp4; codecs="avc1.42E01E"'); this.sb.mode = 'segments'; this.sb.addEventListener('updateend', () => { this._trim(false); pump(); }); } catch (e) { this._scheduleRetry('format non pris en charge'); return; }
          const reader = r.body.getReader();
          for (;;) {
            const { done, value } = await reader.read();
            if (done) break;
            gotData = true; clearTimeout(guard);
            if (this.queue.length > 300) { this._scheduleRetry('lecture trop lente'); return; }   // jamais de file qui grossit sans fin
            this.queue.push(value); pump();
            if (this.mode !== 'mse') { this._state('mse', this._why); this._watchFrozen(); v.play().catch(() => {}); }
          }
          this._scheduleRetry('flux HTTP terminé');
        } catch (e) { if (!abort.signal.aborted && !this.stopped) this._scheduleRetry('flux HTTP en erreur'); }
      };
      if (ms.readyState === 'open') run(); else ms.addEventListener('sourceopen', run, { once: true });
    }

    /** Garde un tampon court et reste près du direct (latence). */
    _trim(force) {
      const v = this.video, sb = this.sb;
      if (!sb || sb.updating || !v.buffered.length) return;
      const start = v.buffered.start(0), end = v.buffered.end(v.buffered.length - 1);
      if (end - v.currentTime > 2) v.currentTime = end - 0.4;
      if (force || end - start > 10) { try { sb.remove(start, Math.max(start, end - 4)); } catch (e) { /* en cours */ } }
    }

    // --- surveillance : flux figé -------------------------------------------------------------------------
    _watchFrozen() {
      clearInterval(this._watch);
      let last = -1, stuck = 0;
      this._watch = setInterval(() => {
        const v = this.video;
        if (document.hidden) return;
        if (v.paused) v.play().catch(() => {});
        stuck = (v.currentTime === last) ? stuck + 1 : 0; last = v.currentTime;
        if (stuck >= 3) this._scheduleRetry('flux figé');
      }, 3000);
    }
  }

  window.NvrPlayer = { LivePlayer, supportedCodecs, rtcAllowed, wsAllowed };
})();
