<?php
// Simulate admin "Start & pair players" on tournament 66 (5-player league_playoffs)
// and inspect round 1: matches + byes + coverage.
use App\Service\Tournament\MatchService;
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/config/bootstrap.php';
use Cake\ORM\Locator\TableLocator;
$locator = new TableLocator();
function t(string $name) { static $l = null; if ($l === null) { $l = new Cake\ORM\Locator\TableLocator(); } return $l->get($name); }

$tid = 66;
$t = t('Tournaments')->get($tid);
echo "Before start: status={$t->get('status')} total_rounds={$t->get('total_rounds')} filled={$t->get('filled_slots')}\n";

$ms = new MatchService();
$created = $ms->start($t);
echo "start() created matches: $created\n";

$t = t('Tournaments')->get($tid);
echo "After start: status={$t->get('status')} total_rounds={$t->get('total_rounds')}\n";

$matches = t('Matches');
$byes = t('TournamentByes');
$r1matches = $matches->find()->where(['Matches.tournament_id' => $tid, 'Matches.round_number' => 1])->orderBy(['Matches.id' => 'ASC'])->all();
$r1byes = $byes->find()->where(['TournamentByes.tournament_id' => $tid, 'TournamentByes.round_number' => 1])->all();

echo "\nRound 1 matches (" . count($r1matches) . "):\n";
foreach ($r1matches as $m) {
    echo "  #{$m->get('id')}: #{$m->get('white_player_id')} vs #{$m->get('black_player_id')} ({$m->get('status')})\n";
}
echo "Round 1 byes (" . count($r1byes) . "):\n";
foreach ($r1byes as $b) {
    echo "  bye: #{$b->get('user_id')} pts={$b->get('points_awarded')}\n";
}

$covered = [];
foreach ($r1matches as $m) { $covered[(int)$m->get('white_player_id')] = true; $covered[(int)$m->get('black_player_id')] = true; }
foreach ($r1byes as $b) { $covered[(int)$b->get('user_id')] = true; }
$regs = t('TournamentRegistrations')->find()->where(['TournamentRegistrations.tournament_id' => $tid])->all();
$missing = [];
foreach ($regs as $r) { if (!isset($covered[(int)$r->get('user_id')])) $missing[] = (int)$r->get('user_id'); }
echo "\nCoverage: " . count($covered) . "/" . count($regs) . "  missing: " . (count($missing) ? implode(',', $missing) : '(none)') . "\n";
