<?php
// Inspect Rapid_d27122026_c2 (tournament 66) and coverage in round 1.
$pdo = new PDO('mysql:host=localhost;dbname=chess_arena', 'root', '');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$tid = 66;
$t = $pdo->prepare("SELECT id, title, tournament_format, filled_slots, max_slots, total_rounds, status FROM tournaments WHERE id=?");
$t->execute([$tid]);
$row = $t->fetch(PDO::FETCH_ASSOC);
echo "TOURNAMENT #{$tid}:\n";
foreach ($row as $k => $v) { echo "  $k: $v\n"; }

$format = $row['tournament_format'];
$n = (int)$row['filled_slots'];

echo "\nREGISTRATIONS:\n";
$stmt = $pdo->prepare("SELECT r.id, r.user_id, u.username FROM tournament_registrations r JOIN users u ON u.id=r.user_id WHERE r.tournament_id=? ORDER BY r.id");
$stmt->execute([$tid]);
$regs = $stmt->fetchAll(PDO::FETCH_ASSOC);
foreach ($regs as $r) { echo "  reg#{$r['id']} user#{$r['user_id']} {$r['username']}\n"; }
echo "  total registrations: " . count($regs) . "\n";

echo "\nBYES round 1:\n";
$stmt = $pdo->prepare("SELECT b.id, b.user_id, u.username, b.round_number, b.points_awarded FROM tournament_byes b JOIN users u ON u.id=b.user_id WHERE b.tournament_id=? AND b.round_number=1");
$stmt->execute([$tid]);
foreach ($stmt as $b) { echo "  bye#{$b['id']} user#{$b['user_id']} {$b['username']} round={$b['round_number']} pts={$b['points_awarded']}\n"; }
if ($stmt->fetchAll() === [] && false) {}

echo "\nMATCHES round 1:\n";
$stmt = $pdo->prepare("SELECT id, round_number, white_player_id, black_player_id, result, status FROM matches WHERE tournament_id=? AND round_number=1 ORDER BY id");
$stmt->execute([$tid]);
$m1 = $stmt->fetchAll(PDO::FETCH_ASSOC);
foreach ($m1 as $m) {
    echo "  match#{$m['id']} r{$m['round_number']} W=#{$m['white_player_id']} B=#{$m['black_player_id']} {$m['result']}/{$m['status']}\n";
}
echo "  round-1 matches: " . count($m1) . "\n";

// Coverage round 1
$covered = [];
foreach ($m1 as $m) { $covered[(int)$m['white_player_id']] = true; $covered[(int)$m['black_player_id']] = true; }
foreach ($pdo->prepare("SELECT user_id FROM tournament_byes WHERE tournament_id=? AND round_number=1") as $b) { $covered[(int)$b['user_id']] = true; }
$regUsers = array_map(fn($r) => (int)$r['user_id'], $regs);
$missing = array_values(array_diff($regUsers, array_keys($covered)));
echo "\nRound-1 coverage: " . count(array_intersect($regUsers, array_keys($covered))) . "/" . count($regUsers) . "\n";
echo "Players with NO round-1 match or bye: " . (count($missing) ? implode(',', $missing) : '(none)') . "\n";

echo "\nTotal rounds recorded: {$row['total_rounds']}  (expected for format {$format}, n={$n}: ";
if ($format === 'swiss') echo intdiv($n,2) === 0 ? '?' : (int)ceil(log(max(2,$n),2));
elseif ($format === 'elimination') echo (int)ceil(log(max(2,$n),2));
else echo ($n % 2 === 0 ? $n - 1 : $n) . ($n >= 4 ? ' + 2 playoff' : '') ;
echo ")\n";
