<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Tournament;

use App\Service\Tournament\MatchService;
use App\Service\Tournament\PayoutService;
use App\Service\Tournament\TournamentService;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Many contests with different entry limits (player counts) and formats.
 *
 * Proves that for any field size the tournament builds the correct number of
 * rounds, plays them, and resolves exactly three winners (runner-up and third
 * place included) with the full prize pool distributed.
 *
 * Field sizes include non power-of-two elimination brackets (byes) and large
 * round-robins (league playoffs).
 */
class TournamentMultiContestSizeTest extends TestCase
{
    /** @var int<min,> */
    private int $adminId = 1;

    /** @var array<int, int> Tournament ids created in this test, for teardown. */
    private array $createdTournamentIds = [];

    /**
     * Data provider: label, format, player ratings (count = entry limit).
     *
     * 'elimination' fields of 3..20 exercise byes in non power-of-two brackets.
     * 'league_playoffs' fields of 3..20 exercise the round-robin + playoffs.
     */
    public static function contestProvider(): array
    {
        $elim = static fn(int $n): array => array_map(
            static fn(int $i): int => 2800 - $i * 100,
            range(0, $n - 1),
        );
        $league = static fn(int $n): array => array_map(
            static fn(int $i): int => 2800 - $i * 75,
            range(0, $n - 1),
        );

        return [
            'elimination 2 (final only, no third place)' => ['elim-2', 'elimination', $elim(2)],
            'elimination 3 (bye to final)' => ['elim-3', 'elimination', $elim(3)],
            'elimination 4' => ['elim-4', 'elimination', $elim(4)],
            'elimination 5 (bye)' => ['elim-5', 'elimination', $elim(5)],
            'elimination 8' => ['elim-8', 'elimination', $elim(8)],
            'elimination 15 (byes)' => ['elim-15', 'elimination', $elim(15)],
            'elimination 16' => ['elim-16', 'elimination', $elim(16)],
            'elimination 20 (byes)' => ['elim-20', 'elimination', $elim(20)],
            'elimination 32' => ['elim-32', 'elimination', $elim(32)],
            'league 3 (standings decide)' => ['league-3', 'league_playoffs', $league(3)],
            'league 4 (semifinals)' => ['league-4', 'league_playoffs', $league(4)],
            'league 5' => ['league-5', 'league_playoffs', $league(5)],
            'league 6' => ['league-6', 'league_playoffs', $league(6)],
            'league 8' => ['league-8', 'league_playoffs', $league(8)],
            'league 15 (14 rounds + playoffs)' => ['league-15', 'league_playoffs', $league(15)],
            'league 20 (19 rounds + playoffs)' => ['league-20', 'league_playoffs', $league(20)],
        ];
    }

    #[DataProvider('contestProvider')]
    public function testContestOfAnySizeResolvesThreeWinners(
        string $label,
        string $format,
        array $ratings,
    ): void {
        $playerCount = count($ratings);
        $this->assertGreaterThanOrEqual(2, $playerCount);

        $result = $this->runTournament('Multi ' . $label, $format, $ratings);

        // A 2-player final has no third place, so two winners is correct.
        $expectedPaid = $playerCount >= 3 ? 3 : 2;
        $this->assertSame(
            $expectedPaid,
            $result['paid'],
            "{$label}: exactly three winners must be paid (two for a 2-player final)",
        );

        $this->assertArrayHasKey(1, $result['standings']);
        $this->assertArrayHasKey(2, $result['standings']);
        if ($playerCount >= 3) {
            $this->assertArrayHasKey(3, $result['standings'], "{$label}: third place must exist");
        }

        // The whole collected pool must be distributed (allow entry-fee rounding).
        $this->assertEqualsWithDelta(
            100000.0,
            $result['totalPrize'],
            0.10,
            "{$label}: full prize pool must be paid out",
        );

        // Rounds must actually have been played: max round played equals total rounds.
        $expectedTotalRounds = $result['expectedTotalRounds'];
        $this->assertSame(
            $expectedTotalRounds,
            $result['totalRounds'],
            "{$label}: total rounds must be {$expectedTotalRounds}",
        );
        $this->assertSame(
            $expectedTotalRounds,
            $result['maxRoundPlayed'],
            "{$label}: every scheduled round must be played",
        );
    }

    public function testEliminationAndLeagueUseDifferentRoundCounts(): void
    {
        // Same field size, different formats, must both finish with three winners.
        $ratings = [2800, 2600, 2400, 2200, 2000, 1800, 1600, 1400, 1200, 1000];

        $elim = $this->runTournament('Compare elimination 10', 'elimination', $ratings);
        $league = $this->runTournament('Compare league 10', 'league_playoffs', $ratings);

        $this->assertSame(3, $elim['paid']);
        $this->assertSame(3, $league['paid']);

        // Elimination needs ceil(log2(N)) rounds; league needs N-1 league rounds + 2 playoffs (N is even here).
        $expectedElimRounds = (int)ceil(log(count($ratings), 2));
        $this->assertSame($expectedElimRounds, $elim['totalRounds']);

        $leagueRounds = count($ratings) - 1;
        $this->assertSame($leagueRounds, $league['leagueRounds']);
        $this->assertSame($leagueRounds + 2, $league['totalRounds']);
    }

    public function testRoundTreeLinksBracketAndPlayoffs(): void
    {
        // 8-player elimination: 3 rounds, each later match fed by two earlier ones.
        $elim = $this->runTournament('Tree elimination 8', 'elimination', range(2800, 2100, -100));
        $tree = $this->buildTree('Tree elimination 8');

        $this->assertTrue($tree['is_elimination']);
        $this->assertCount(3, $tree['rounds'], '8-player elimination needs 3 rounds');
        $this->assertSame(3, $elim['totalRounds']);

        // Round 1 has 4 matches, round 2 has 2, round 3 has 2 (final + 3rd place).
        $this->assertCount(4, $tree['rounds'][0]['matches']);
        $this->assertCount(2, $tree['rounds'][1]['matches']);
        $this->assertCount(2, $tree['rounds'][2]['matches']);

        // The final (round 3, first match) is fed by the two semifinals.
        $final = $tree['rounds'][2]['matches'][0];
        $this->assertNotEmpty($final['feeds'], 'Final must be fed by the semifinals');
        $this->assertCount(2, array_filter($final['feeds'], fn($x) => $x !== null));

        // The third-place playoff is not fed by a later round and sits in the final round.
        $thirdPlace = null;
        foreach ($tree['rounds'][2]['matches'] as $m) {
            if ($m['is_third_place']) {
                $thirdPlace = $m;
            }
        }
        $this->assertNotNull($thirdPlace, 'Third-place playoff must exist in an 8-player elimination');
        $this->assertSame([], $thirdPlace['feeds'], 'Third-place playoff feeds no later round');
    }

    public function testRoundTreeForLeagueGroupsRoundsByRound(): void
    {
        // 6-player league + playoffs: 5 league rounds + semifinals + final = 7 rounds.
        $tree = $this->buildTree('Tree league 6', 'league_playoffs', range(2700, 2250, -90));
        $this->assertTrue($tree['is_league']);
        $this->assertSame(5, $tree['league_rounds'], '6-player round-robin needs 5 league rounds');
        $this->assertCount(7, $tree['rounds'], '5 league rounds + 2 playoff rounds = 7');

        $labels = array_values($tree['round_labels']);
        $this->assertSame('League round 1', $labels[0]);
        $this->assertSame('Semifinals', $labels[5]);
        $this->assertSame('Final + 3rd place', $labels[6]);
    }

    /**
     * Build a tournament, settle it and return its round tree.
     *
     * @return array<string, mixed>
     */
    private function buildTree(string $title, string $format = 'elimination', array $ratings = []): array
    {
        if ($ratings === []) {
            $ratings = range(2800, 2100, -100);
        }
        $this->createAndSettle($title, $format, $ratings);
        $tournaments = $this->getTableLocator()->get('Tournaments');
        $tournament = $tournaments->find()->orderBy(['Tournaments.id' => 'DESC'])->first();
        $this->assertNotNull($tournament);

        return (new MatchService())->roundTree($tournament);
    }

    /**
     * Create and settle a minimal elimination contest and return the entity.
     *
     * @return \App\Model\Entity\Tournament
     */
    private function createAndSettle(string $title, string $format, array $ratings): \App\Model\Entity\Tournament
    {
        $svc = new TournamentService();
        $matches = $this->getTableLocator()->get('Matches');
        $regs = $this->getTableLocator()->get('TournamentRegistrations');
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
            $userId = $this->makePlayer('tree_' . $tournamentId . '_' . $i, $rating);
            $reg = $regs->newEntity([
                'tournament_id' => $tournamentId,
                'user_id' => $userId,
                'score' => 0, 'time_bonus' => 0, 'wins' => 0, 'draws' => 0, 'losses' => 0,
                'rank' => 0, 'prize_won' => 0, 'status' => 'Registered',
                'registered_at' => date('Y-m-d H:i:s'),
            ]);
            $this->assertNotFalse($regs->save($reg));
        }

        $matchService = new MatchService();
        $matchService->start($tournament);
        $guard = 0;
        while ($guard++ < 1000) {
            $live = $matches->find()
                ->where(['Matches.tournament_id' => $tournamentId, 'Matches.status' => 'Live'])
                ->orderBy(['Matches.round_number' => 'ASC', 'Matches.id' => 'ASC'])
                ->all()->toList();
            if ($live === []) { break; }
            foreach ($live as $m) {
                $matchService->forceResult($m, ((int)$m->get('id') % 2 === 0) ? 'White_Win' : 'Black_Win', 'admin_simulation');
            }
        }
        $svc->settle($tournament, $this->adminId);

        return $tournaments->get($tournamentId);
    }

    /**
     * Create, fill, play every round (the service advances automatically) and
     * settle a contest, returning the key facts.
     *
     * @return array{
     *     standings: array<int, \App\Model\Entity\TournamentRegistration>,
     *     paid: int,
     *     totalPrize: float,
     *     totalRounds: int,
     *     maxRoundPlayed: int,
     *     leagueRounds: int
     * }
     */
    private function runTournament(string $title, string $format, array $ratings): array
    {
        $svc = new TournamentService();
        $matches = $this->getTableLocator()->get('Matches');
        $regs = $this->getTableLocator()->get('TournamentRegistrations');
        $tournaments = $this->getTableLocator()->get('Tournaments');

        $playerCount = count($ratings);
        $entryFee = 100000 / $playerCount;

        $tournament = $svc->create([
            'title' => $title,
            'category' => \App\Service\Tournament\TimeControl::BLITZ,
            'tournament_format' => $format,
            'max_slots' => $playerCount,
            'entry_fee' => $entryFee,
            'platform_fee' => 0,
            'prize_pool' => 100000,
            'prize_breakdown' => (new PayoutService())->templateRows('top3'),
            'prize_winners_count' => 3,
            'base_seconds' => 180,
            'increment_seconds' => 0,
            'rules' => '',
            'start_time' => date('Y-m-d H:i:s'),
        ], $this->adminId);
        $tournamentId = (int)$tournament->get('id');
        $this->createdTournamentIds[] = $tournamentId;

        $tournament = $tournaments->get($tournamentId);
        $tournament->set('filled_slots', $playerCount);
        $tournaments->save($tournament);

        foreach ($ratings as $i => $rating) {
            $userId = $this->makePlayer('multi_' . $tournamentId . '_' . $i, $rating);
            $reg = $regs->newEntity([
                'tournament_id' => $tournamentId,
                'user_id' => $userId,
                'score' => 0,
                'time_bonus' => 0,
                'wins' => 0,
                'draws' => 0,
                'losses' => 0,
                'rank' => 0,
                'prize_won' => 0,
                'status' => 'Registered',
                'registered_at' => date('Y-m-d H:i:s'),
            ]);
            $saved = $regs->save($reg);
            $this->assertNotFalse($saved, 'Registration must be saved: ' . json_encode($reg?->getErrors()));
        }

        $matchService = new MatchService();
        $matchService->start($tournament);

        $guard = 0;
        while ($guard++ < 1000) {
            $live = $matches->find()
                ->where([
                    'Matches.tournament_id' => $tournamentId,
                    'Matches.status' => 'Live',
                ])
                ->orderBy(['Matches.round_number' => 'ASC', 'Matches.id' => 'ASC'])
                ->all()
                ->toList();
            if ($live === []) {
                break;
            }
            foreach ($live as $match) {
                $forced = ((int)$match->get('id') % 2 === 0) ? 'White_Win' : 'Black_Win';
                $matchService->forceResult($match, $forced, 'admin_simulation');
            }
        }

        $settled = $svc->settle($tournament, $this->adminId);

        // Re-read the tournament from the DB so total_rounds reflects any
        // updates the match engine wrote while playing the rounds.
        $tournament = $tournaments->get($tournamentId);

        $maxRoundPlayed = 0;
        foreach ($matches->find()->where(['Matches.tournament_id' => $tournamentId])->all() as $m) {
            $maxRoundPlayed = max($maxRoundPlayed, (int)$m->get('round_number'));
        }

        // League rounds: single round-robin is N-1 (even N) or N (odd N, with byes).
        $leagueRounds = $playerCount % 2 === 0 ? $playerCount - 1 : $playerCount;
        // Playoff rounds (semifinals + final/third-place) exist only for N >= 4.
        $expectedTotalRounds = $format === 'league_playoffs'
            ? ($playerCount >= 4 ? $leagueRounds + 2 : $leagueRounds)
            : (int)ceil(log(max(2, $playerCount), 2));

        return [
            'standings' => $settled['standings'],
            'paid' => count(array_filter($settled['standings'], fn($r) => (float)$r->get('prize_won') > 0)),
            'totalPrize' => array_sum(array_map(fn($r) => (float)$r->get('prize_won'), $settled['standings'])),
            'totalRounds' => (int)$tournament->get('total_rounds'),
            'maxRoundPlayed' => $maxRoundPlayed,
            'leagueRounds' => $leagueRounds,
            'expectedTotalRounds' => $expectedTotalRounds,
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
            'email' => $username . '@multi.test',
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
        $admin = $users->find()->where(['username' => 'multi_admin'])->first();
        if ($admin === null) {
            $admin = $users->newEntity([
                'role_id' => 1,
                'username' => 'multi_admin',
                'email' => 'multi_admin@multi.test',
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
            if ($tournaments->get($id) !== null) {
                $tournaments->delete($tournaments->get($id));
            }
        }
        $this->createdTournamentIds = [];
    }
}
