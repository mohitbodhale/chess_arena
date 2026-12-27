<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Tournament;

use App\Model\Entity\TournamentRegistration;
use App\Service\Tournament\EliminationBracket;
use App\Service\Tournament\PayoutService;
use App\Service\Tournament\RankingService;
use PHPUnit\Framework\TestCase;

class EliminationBracketTest extends TestCase
{
    public function testThirtyPlayersReceiveTwoSeededByesAndFourteenFirstRoundGames(): void
    {
        $bracket = new EliminationBracket();
        $pairings = $bracket->firstRound(range(1, 30));
        $games = array_filter($pairings, static fn(array $pairing): bool => count($pairing['player_ids']) === 2);
        $byes = array_filter($pairings, static fn(array $pairing): bool => count($pairing['player_ids']) === 1);
        $participants = array_merge(...array_column($pairings, 'player_ids'));

        self::assertSame(5, $bracket->roundCount(30));
        self::assertCount(16, $pairings);
        self::assertCount(14, $games);
        self::assertCount(2, $byes);
        self::assertSame([1, 2], array_values(array_map(
            static fn(array $bye): int => $bye['player_ids'][0],
            $byes,
        )));
        sort($participants);
        self::assertSame(range(1, 30), $participants);
    }

    public function testFortyPlayersReceiveTwentyFourSeededByesAndEightFirstRoundGames(): void
    {
        $bracket = new EliminationBracket();
        $pairings = $bracket->firstRound(range(1, 40));
        $games = array_filter($pairings, static fn(array $pairing): bool => count($pairing['player_ids']) === 2);
        $byes = array_filter($pairings, static fn(array $pairing): bool => count($pairing['player_ids']) === 1);
        $byePlayerIds = array_values(array_map(
            static fn(array $bye): int => $bye['player_ids'][0],
            $byes,
        ));
        sort($byePlayerIds);

        self::assertSame(6, $bracket->roundCount(40));
        self::assertCount(32, $pairings);
        self::assertCount(8, $games);
        self::assertCount(24, $byes);
        self::assertSame(range(1, 24), $byePlayerIds);
    }

    public function testAdvancersArePairedInBracketOrderAndDrawDoesNotAdvanceEitherPlayer(): void
    {
        $bracket = new EliminationBracket();
        $pairings = $bracket->nextRound(array_combine(range(1, 8), range(101, 108)));
        self::assertCount(4, $pairings);
        self::assertSame(
            [
                ['bracket_position' => 1, 'player_ids' => [101, 102]],
                ['bracket_position' => 2, 'player_ids' => [103, 104]],
                ['bracket_position' => 3, 'player_ids' => [105, 106]],
                ['bracket_position' => 4, 'player_ids' => [107, 108]],
            ],
            $pairings,
        );

        $ranking = new RankingService();
        $white = $this->registration(1);
        $black = $this->registration(2);
        $ranking->awardElimination($white, $black, 'Draw');
        self::assertSame(0.0, $white->points());
        self::assertSame(0.0, $black->points());
        $ranking->awardElimination($white, $black, 'White_Win');
        self::assertSame(1.0, $white->points());
        self::assertSame(0.0, $black->points());
        self::assertSame(1, $white->get('wins'));
        self::assertSame(1, $black->get('losses'));
    }

    public function testOfficialPodiumOverridesScoreTiebreaks(): void
    {
        $ranking = new RankingService();
        $registrations = [
            $this->registration(1, 2),
            $this->registration(2, 8),
            $this->registration(3, 4),
            $this->registration(4, 10),
        ];

        $ranked = $ranking->rank($registrations, [], [
            1 => 2,
            2 => 3,
            3 => 1,
        ]);

        self::assertSame(3, (int)$ranked[1]->get('user_id'));
        self::assertSame(1, (int)$ranked[2]->get('user_id'));
        self::assertSame(2, (int)$ranked[3]->get('user_id'));
        self::assertSame(4, (int)$ranked[4]->get('user_id'));
    }

    public function testPodiumPayoutAlwaysHasOnlyThreePlaces(): void
    {
        $payouts = new PayoutService();
        $ladder = $payouts->podiumBreakdown(40);

        self::assertCount(3, $ladder);
        self::assertSame(['Winner', 'Runner Up', 'Third Place'], array_column($ladder, 'label'));
        self::assertSame(100.0, $payouts->totalPercentage($ladder));
    }

    private function registration(int $userId, int $score = 0): TournamentRegistration
    {
        return new TournamentRegistration([
            'id' => $userId,
            'user_id' => $userId,
            'score' => $score,
            'time_bonus' => 0,
            'wins' => 0,
            'draws' => 0,
            'losses' => 0,
        ]);
    }
}
