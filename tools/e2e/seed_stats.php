<?php
// Données fictives pour la revue visuelle des statistiques (jamais utilisé en production) : événements, cumuls, connexions, visionnage.
require '/home/user/abcam/app/vendor/autoload.php';
$app = require '/home/user/abcam/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
mt_srand(42);
$tz = 'Europe/Paris'; $now = Carbon\CarbonImmutable::now($tz);
$types = ['person' => 40, 'vehicle' => 24, 'animal' => 14, 'package' => 4, 'motion' => 18];
$pick = function () use ($types) { $r = mt_rand(1, array_sum($types)); foreach ($types as $t => $w) { if (($r -= $w) <= 0) return $t; } return 'motion'; };
$rows = [];
for ($d = 29; $d >= 0; $d--) {
    $day = $now->subDays($d)->startOfDay();
    foreach ([1, 2] as $cam) {
        $n = mt_rand(6, 38) * ($cam === 1 ? 2 : 1);
        for ($i = 0; $i < $n; $i++) {
            $peak = [7, 8, 8, 12, 13, 17, 18, 18, 19, 20, 22, 2][mt_rand(0, 11)]; $h = mt_rand(0, 3) === 0 ? mt_rand(0, 23) : $peak;
            $t = $day->setTime($h, mt_rand(0, 59), mt_rand(0, 59)); if ($t->greaterThan($now)) { continue; }
            $type = $pick(); $dur = mt_rand(4, 45); $ai = mt_rand(0, 9) < 7 ? ($type === 'motion' ? 'none' : 'done') : 'failed';
            $rows[] = ['camera_id' => $cam, 'started_at' => $t->utc()->format('Y-m-d H:i:s'), 'ended_at' => $t->addSeconds($dur)->utc()->format('Y-m-d H:i:s'), 'type' => $type, 'confidence' => mt_rand(40, 96), 'source' => 'motion', 'locked' => 0, 'ai_status' => $ai, 'description' => $type === 'person' ? 'Une personne traverse la cour.' : null];
        }
    }
}
foreach (array_chunk($rows, 200) as $c) { DB::table('events')->insert($c); }
$users = DB::table('users')->pluck('id', 'login');
foreach (range(0, 20) as $d) {
    foreach ($users as $login => $uid) {
        $day = $now->subDays($d)->format('Y-m-d');
        if (mt_rand(0, 3) > 0) { for ($k = 0; $k < mt_rand(1, 3); $k++) { DB::table('audit_log')->insert(['created_at' => $now->subDays($d)->setTime(mt_rand(6, 22), mt_rand(0, 59))->utc()->format('Y-m-d H:i:s'), 'user_id' => $uid, 'login' => $login, 'action' => 'login_ok']); } }
        if (mt_rand(0, 9) === 0) { DB::table('audit_log')->insert(['created_at' => $now->subDays($d)->setTime(mt_rand(0, 23), 5)->utc()->format('Y-m-d H:i:s'), 'user_id' => null, 'login' => $login, 'action' => 'login_failed']); }
        foreach ([1, 2] as $cam) { DB::table('usage_daily')->insert(['day' => $day, 'user_id' => $uid, 'camera_id' => $cam, 'kind' => 'live', 'minutes' => mt_rand(0, 90)]); DB::table('usage_daily')->insert(['day' => $day, 'user_id' => $uid, 'camera_id' => $cam, 'kind' => 'playback', 'minutes' => mt_rand(0, 25)]); }
    }
}
App\Support\StatsRollup::run(true);
// L'historique ancien (au-delà de la rétention) est reconstitué directement dans les cumuls.
$old = [];
for ($d = 29; $d >= 8; $d--) { $day = $now->subDays($d)->format('Y-m-d'); foreach ([1, 2] as $cam) { foreach ([7, 8, 12, 13, 17, 18, 19, 20, 22] as $h) { foreach (['person', 'vehicle', 'animal', 'motion'] as $t) { if (mt_rand(0, 2) === 0) { continue; } $old[] = ['day' => $day, 'camera_id' => $cam, 'type' => $t, 'hour' => $h, 'events' => mt_rand(1, 9), 'duration_s' => mt_rand(10, 200), 'conf_sum' => mt_rand(60, 700), 'ai_done' => mt_rand(0, 4), 'ai_none' => mt_rand(0, 2), 'ai_failed' => 0]; } } } }
DB::table('stats_daily')->where('day', '<', $now->subDays(7)->format('Y-m-d'))->delete();
foreach (array_chunk($old, 200) as $c) { DB::table('stats_daily')->insert($c); }
echo "graine : " . count($rows) . " événements\n";
