<?php

use App\Support\CoreClient;
use App\Support\CoreUnavailable;

it('le chemin du socket de nvr-core est le même côté Laravel et côté Python', function () {
    $py = file_get_contents(base_path('../core/nvr_core/__main__.py'));
    expect(preg_match('/NVR_CORE_SOCKET",\s*"([^"]+)"/', $py, $m))->toBe(1);
    expect(config('nvr.core_socket'))->toBe($m[1]);
    expect(file_get_contents(base_path('../install.sh')))->toContain('NVR_CORE_SOCKET '.$m[1]);
    expect(file_get_contents(base_path('../deploy/systemd/nvr-core.service')))->toContain('RuntimeDirectory=nvr-core'); // /run/nvr-core
});

it('dialogue réellement avec nvr-core (processus Python, socket Unix)', function () {
    $py = getenv('NVR_TEST_PYTHON');
    if (! $py || ! is_file($py)) {
        $this->markTestSkipped('NVR_TEST_PYTHON non défini');
    }
    $dir = sys_get_temp_dir().'/nvrlive'.bin2hex(random_bytes(4));
    mkdir($dir);
    $sock = $dir.'/core.sock';
    file_put_contents($dir.'/runtime.json', json_encode(['scan_subnets' => ['192.168.1.0/24']]));
    $proc = proc_open([$py, '-c', 'from nvr_core.__main__ import serve; serve()'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes,
        base_path('../core'), ['NVR_CORE_SOCKET' => $sock, 'NVR_RUNTIME_JSON' => $dir.'/runtime.json', 'NVR_STORAGE_ROOT' => $dir, 'PATH' => getenv('PATH')]);
    try {
        for ($i = 0; $i < 50 && ! file_exists($sock); $i++) {
            usleep(100000);
        }
        $c = new CoreClient($sock);
        [$code, $d] = $c->get('/health');
        expect($code)->toBe(200)->and($d['ok'])->toBeTrue();
        [$code, $d] = $c->post('/scan', ['subnets' => ['8.8.8.0/24']]);
        expect($code)->toBe(400);   // refusé par le service lui-même
        [$code] = $c->post('/probe', ['ip' => '192.168.9.9', 'username' => 'a', 'password' => 'b']);
        expect($code)->toBe(403);
        [$code] = $c->post('/ptz/9/stop');   // corps vide : doit être envoyé comme {} et traité (404 = caméra inconnue), pas rejeté (400)
        expect($code)->toBe(404);
    } finally {
        proc_terminate($proc);
        proc_close($proc);
    }
    expect(fn () => (new CoreClient($sock))->get('/health'))->toThrow(CoreUnavailable::class);
});
