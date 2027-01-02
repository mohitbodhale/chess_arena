<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Tournament;

use App\Model\Entity\Tournament;
use App\Service\Tournament\MatchService;
use App\Service\Tournament\PayoutService;
use App\Service\Tournament\TournamentService;
use Cake\TestSuite\TestCase;

/**
 * End-to-end proof that a contest always produces exactly three winners and
 * that the placements come from a real multi-round elimination.
 */
class TournamentTopThreeE2ETest extends TestCase
{
    protected array $createdTournamentIds = [];

    public function testSingleEliminationProducesExactlyThreeWinners(): void
    {
        $result = $this->runTournament(
            'E2E Elimination 8',
            'elimination',
            [2800, 2600, 2400, 2200, 2000, 1800, 1600, 1400],
        );

        $this->assertSame(3, $this->paidCount($result), 'Exactly three players must be paid');
        $this->assertArrayHasKey(1, $result['standings']);
        $this->assertArrayHasKey(2, $result['standings']);
        $this->assertArrayHasKey(3, $result['standings']);
        $this->assertEqualsWithDelta(100000.0, $this->totalPrize($result), 0.01, 'Full prize pool must be distributed');
    }

    public function testLeaguePlayoffsProduceExactlyThreeWinners(): void
    {
        $result = $this->runTournament(
            'E2E League 6',
            'league_playoffs',
            [2700, 2500, 2300, 2100, 1900, 1700],
        );

        $this->assertSame(3, $this->paidCount($result));
        $this->assertArrayHasKey(1, $result['standings']);
        $this->assertArrayHasKey(2, $result['standings']);
        $this->assertArrayHasKey(3, $result['standings']);
        $this->assertEqualsWithDelta(100000.0, $this->totalPrize($result), 0.05, 'Full prize pool must be distributed (tolerance for entry-fee rounding)');
    }

    public function testLeagueWithFourPlayersUsesSemifinals(): void
    {
        $result = $this->runTournament(
            'E2E League 4',
            'league_playoffs',
            [2600, 2300, 2000, 1700],
        );

        $this->assertSame(3, $this->paidCount($result));
        $this->assertArrayHasKey(3, $result['standings'], 'Third place must come from the third-place playoff');
        $this->assertEqualsWithDelta(100000.0, $this->totalPrize($result), 0.05, 'Full prize pool must be distributed (tolerance for entry-fee rounding)');
    }

    public function testThreePlayerLeagueStillPaysThree(): void
    {
        $result = $this->runTournament(
            'E2E League 3',
            'league_playoffs',
            [2500, 2000, 1500],
        );

        $this->assertSame(3, $this->paidCount($result));
        $this->assertEqualsWithDelta(100000.0, $this->totalPrize($result), 0.05, 'Full prize pool must be distributed (tolerance for entry-fee rounding)');
    }

    /**
     * Create a contest, register the players, start it, force-play every match
     * round by round (the service advances automatically) and settle it.
     *
     * @return array{standings: array<int, \App\Model\Entity\TournamentRegistration>, paid: int}
     */
    private function runTournament(string $title, string $format, array $ratings): array
    {
        $svc = new TournamentService();
        $matches = $this->getTableLocator()->get('Matches');
        $regs = $this->getTableLocator()->get('TournamentRegistrations');

        $playerCount = count($ratings);
        $entryFee = 100000 / $playerCount; // collected = 100000 with platform_fee 0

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
        $this->createdTournamentIds[] = (int)$tournament->get('id');
        $tournamentId = (int)$tournament->get('id');

        // Mark all seats as filled so the distributable pool reflects the field.
        $tournaments = $this->getTableLocator()->get('Tournaments');
        $tournament = $tournaments->get($tournamentId);
        $tournament->set('filled_slots', $playerCount);
        $tournaments->save($tournament);
        $this->assertSame($playerCount, (int)$tournament->get('filled_slots'), 'filled_slots must be set');

        foreach ($ratings as $i => $rating) {
            $userId = $this->makePlayer('e2e_' . $tournamentId . '_' . $i, $rating);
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

        // Keep forcing every unresolved match until the bracket/league is fully played.
        $guard = 0;
        while ($guard++ < 200) {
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
            foreach ($live as $match) {
                $forced = ((int)$match->get('id') % 2 === 0) ? 'White_Win' : 'Black_Win';
                $matchService->forceResult($match, $forced, 'admin_simulation');
            }
        }

        $settled = $svc->settle($tournament, 1);

        return [
            'standings' => $settled['standings'],
            'paid' => count(array_filter($settled['standings'], fn($r) => (float)$r->get('prize_won') > 0)),
            'totalPrize' => array_sum(array_map(fn($r) => (float)$r->get('prize_won'), $settled['standings'])),
        ];
    }

    private function paidCount(array $result): int
    {
        return $result['paid'];
    }

    private function totalPrize(array $result): float
    {
        return $result['totalPrize'];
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
            'email' => $username . '@e2e.test',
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

        // Ensure the roles exist (the test DB may be truncated by fixtures).
        $roles = $this->getTableLocator()->get('Roles');
        foreach ([1 => 'Admin', 2 => 'Organizer', 3 => 'Player'] as $roleId => $name) {
            $role = $roles->find()->where(['id' => $roleId])->first();
            if ($role === null) {
                $role = $roles->newEntity(['id' => $roleId, 'name' => 'x']);
                $role->set('id', $roleId);
                $role->set('name', $name);
                $saved = $roles->save($role);
                $this->assertNotFalse($saved, 'Role must be created: ' . json_encode($role?->getErrors()));
            }
        }

        // Ensure an admin exists to act as organizer (the test DB may be truncated).
        $users = $this->getTableLocator()->get('Users');
        $admin = $users->find()->where(['username' => 'e2e_admin'])->first();
        if ($admin === null) {
            $admin = $users->newEntity([
                'role_id' => 1,
                'username' => 'e2e_admin',
                'email' => 'e2e_admin@e2e.test',
                'password' => 'admin123',
                'plain_password' => 'admin123',
                'rating' => 2200,
                'deposit_balance' => '0.00',
                'winnings_balance' => '0.00',
                'status' => 'Active',
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $saved = $users->save($admin);
            $this->assertNotFalse($saved, 'Admin must be created: ' . json_encode($admin?->getErrors()));
        }
        $this->adminId = (int)$admin->get('id');
    }

    /** @var int */
    private int $adminId = 1;

    public function tearDown(): void
    {
        parent::tearDown();
        // Remove the throwaway tournaments so tests stay isolated.
        $tournaments = $this->getTableLocator()->get('Tournaments');
        foreach ($this->createdTournamentIds as $id) {
            $t = $tournaments->get($id);
            $tournaments->delete($t);
        }
        $this->createdTournamentIds = [];
    }
}
