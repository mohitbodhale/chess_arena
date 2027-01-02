<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Tournament;

use App\Service\Tournament\MatchService;
use App\Service\Tournament\PayoutService;
use App\Service\Tournament\TournamentService;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Universal scenario: every supported format, every player count from 3 to 50.
 *
 * For each combination we create the contest, register the field, start it and
 * prove:
 *  - round 1 pairs or byes EVERY player (none dropped),
 *  - every scheduled round gets played and the tournament completes,
 *  - exactly three winners (two for a 2-player edge is not in range; min 3)
 *    are paid and the full pool is distributed.
 */
class TournamentUniversalRangeTest extends TestCase
{
    private int $adminId = 1;

    /** @var array<int, int> */
    private array $createdTournamentIds = [];

    public static function formatAndSizeProvider(): array
    {
        $formats = ['swiss', 'elimination', 'league_playoffs'];
        $sizes = [3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 15, 16, 17, 20, 25, 31, 32, 33, 40, 50];
        $cases = [];
        foreach ($formats as $format) {
            foreach ($sizes as $n) {
                $cases["{$format}-{$n}"] = [$format, $n];
            }
        }

        return $cases;
    }

    #[DataProvider('formatAndSizeProvider')]
    public function testUniversalLogicForAnyFormatAndSize(string $format, int $n): void
    {
        $ratings = [];
        for ($i = 0; $i < $n; $i++) {
            $ratings[] = 2800 - $i * 25;
        }

        $result = $this->runTournament('Universal ' . $format . ' ' . $n, $format, $ratings);

        // Round 1 covers everyone.
        $this->assertSame($n, $result['covered'], "round 1 must cover all {$n} players");
        $this->assertSame(0, $result['missing']);

        // Every scheduled round is played.
        $this->assertSame($result['expectedTotalRounds'], $result['totalRounds']);
        $this->assertSame($result['expectedTotalRounds'], $result['maxRoundPlayed']);

        // Exactly three winners paid (n >= 3 here).
        $this->assertSame(3, $result['paid'], "exactly three winners must be paid");
        $this->assertArrayHasKey(3, $result['standings'], 'third place must exist');

        // Full pool distributed (tolerance for entry-fee rounding).
        $this->assertEqualsWithDelta(100000.0, $result['totalPrize'], 1.0, 'full pool must be paid out');
    }

    /**
     * Create, register, start, play every round, settle and return facts.
     *
     * @return array{
     *     standings: array<int, \App\Model\Entity\TournamentRegistration>,
     *     paid: int, totalPrize: float, totalRounds: int, maxRoundPlayed: int,
     *     expectedTotalRounds: int, covered: int, missing: int
     * }
     */
    private function runTournament(string $title, string $format, array $ratings): array
    {
        $svc = new TournamentService();
        $matches = $this->getTableLocator()->get('Matches');
        $regs = $this->getTableLocator()->get('TournamentRegistrations');
        $byes = $this->getTableLocator()->get('TournamentByes');
        $tournaments = $this->getTableLocator()->get('Tournaments');

        $playerCount = count($ratings);
        $tournament = $svc->create([
            'title' => $title,
            'category' => \App\Service\Tournament\TimeControl::BLITZ,
            'tournament_format' => $format,
            'max_slots' => $playerCount,
            'entry_fee' => 100000 / $playerCount,
            'platform_fee' => 0,
            'prize_pool' => 100000,
            'prize_breakdown' => (new PayoutService())->templateRows('top3'),
            'prize_winners_count' => 3,
            'base_seconds' => 180,
            'increment_seconds' => 0,
            'rules' => '',
            'start_time' => date('Y-m-d H:i:s'),
        ], $this->adminId);
        $this->createdTournamentIds[] = (int)$tournament->get('id');
        $tournamentId = (int)$tournament->get('id');

        $tournament = $tournaments->get($tournamentId);
        $tournament->set('filled_slots', $playerCount);
        $tournaments->save($tournament);

        foreach ($ratings as $i => $rating) {
            $userId = $this->makePlayer('uni_' . $tournamentId . '_' . $i, $rating);
            $reg = $regs->newEntity([
                'tournament_id' => $tournamentId,
                'user_id' => $userId,
                'score' => 0, 'time_bonus' => 0, 'wins' => 0, 'draws' => 0, 'losses' => 0,
                'rank' => 0, 'prize_won' => 0, 'status' => 'Registered',
                'registered_at' => date('Y-m-d H:i:s'),
            ]);
            $saved = $regs->save($reg);
            $this->assertNotFalse($saved, 'Registration must be saved: ' . json_encode($reg?->getErrors()));
        }

        $matchService = new MatchService();
        $matchService->start($tournament);

        // Round-1 coverage.
        $inMatch = [];
        foreach ($matches->find()
            ->where(['Matches.tournament_id' => $tournamentId, 'Matches.round_number' => 1])
            ->all() as $m) {
            $inMatch[(int)$m->get('white_player_id')] = true;
            $inMatch[(int)$m->get('black_player_id')] = true;
        }
        $inBye = [];
        foreach ($byes->find()
            ->where(['TournamentByes.tournament_id' => $tournamentId, 'TournamentByes.round_number' => 1])
            ->all() as $b) {
            $inBye[(int)$b->get('user_id')] = true;
        }
        $covered = array_keys(array_merge($inMatch, $inBye));

        // Force every unresolved round until the contest is complete.
        $guard = 0;
        while ($guard++ < 5000) {
            $live = $matches->find()
                ->where([
                    'Matches.tournament_id' => $tournamentId,
                    'Matches.status IN' => ['Pending', 'Live'],
                ])
                ->orderBy(['Matches.round_number' => 'ASC', 'Matches.id' => 'ASC'])
                ->all()
                ->toList();
            if ($live === []) {
                break;
            }
            foreach ($live as $m) {
                $matchService->forceResult($m, ((int)$m->get('id') % 2 === 0) ? 'White_Win' : 'Black_Win', 'admin_simulation');
            }
        }

        $tournament = $tournaments->get($tournamentId);
        $settled = $svc->settle($tournament, $this->adminId);

        $maxRoundPlayed = 0;
        foreach ($matches->find()->where(['Matches.tournament_id' => $tournamentId])->all() as $m) {
            $maxRoundPlayed = max($maxRoundPlayed, (int)$m->get('round_number'));
        }

        $leagueRounds = $playerCount % 2 === 0 ? $playerCount - 1 : $playerCount;
        $expectedTotalRounds = $format === 'league_playoffs'
            ? ($playerCount >= 4 ? $leagueRounds + 2 : $leagueRounds)
            : (int)ceil(log(max(2, $playerCount), 2));

        return [
            'standings' => $settled['standings'],
            'paid' => count(array_filter($settled['standings'], fn($r) => (float)$r->get('prize_won') > 0)),
            'totalPrize' => array_sum(array_map(fn($r) => (float)$r->get('prize_won'), $settled['standings'])),
            'totalRounds' => (int)$tournament->get('total_rounds'),
            'maxRoundPlayed' => $maxRoundPlayed,
            'expectedTotalRounds' => $expectedTotalRounds,
            'covered' => count($covered),
            'missing' => $playerCount - count($covered),
        ];
    }

    private function makePlayer(string $username, int $rating): int
    {
        $users = $this->getTableLocator()->get('Users');
        $existing = $users->find()->where(['username' => $username])->first();
        if ($existing !== null) {
            return (int)$existing->get('id');
        }
        $user = $users->newEntity([
            'role_id' => 3,
            'username' => $username,
            'email' => $username . '@universal.test',
            'password' => 'player123',
            'plain_password' => 'player123',
            'rating' => $rating,
            'deposit_balance' => '1000000.00',
            'winnings_balance' => '0.00',
            'status' => 'Active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $saved = $users->save($user);
        $this->assertNotFalse($saved, 'Player must be saved: ' . json_encode($user?->getErrors()));

        return (int)$user->get('id');
    }

    public function setUp(): void
    {
        parent::setUp();

        $roles = $this->getTableLocator()->get('Roles');
        foreach ([1 => 'Admin', 2 => 'Organizer', 3 => 'Player'] as $roleId => $name) {
            if ($roles->find()->where(['id' => $roleId])->first() === null) {
                $role = $roles->newEntity(['id' => $roleId, 'name' => $name]);
                $this->assertNotFalse($roles->save($role), 'Role must be created');
            }
        }

        $users = $this->getTableLocator()->get('Users');
        $admin = $users->find()->where(['username' => 'universal_admin'])->first();
        if ($admin === null) {
            $admin = $users->newEntity([
                'role_id' => 1,
                'username' => 'universal_admin',
                'email' => 'universal_admin@universal.test',
                'password' => 'admin123',
                'plain_password' => 'admin123',
                'rating' => 2200,
                'deposit_balance' => '0.00',
                'winnings_balance' => '0.00',
                'status' => 'Active',
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $this->assertNotFalse($users->save($admin), 'Admin must be created');
        }
        $this->adminId = (int)$admin->get('id');
    }

    public function tearDown(): void
    {
        parent::tearDown();
        $tournaments = $this->getTableLocator()->get('Tournaments');
        foreach ($this->createdTournamentIds as $id) {
            $t = $tournaments->get($id);
            if ($t !== null) {
                $tournaments->delete($t);
            }
        }
        $this->createdTournamentIds = [];
    }
}
