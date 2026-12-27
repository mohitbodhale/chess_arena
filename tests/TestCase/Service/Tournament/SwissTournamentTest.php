<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Tournament;

use App\Model\Entity\TournamentRegistration;
use App\Service\Tournament\MatchService;
use App\Service\Tournament\RankingService;
use Cake\TestSuite\TestCase;

class SwissTournamentTest extends TestCase
{
    public function testSwissPairingsUseEveryPlayerAndAvoidRematches(): void
    {
        $players = [];
        for ($userId = 1; $userId <= 20; $userId++) {
            $players[] = new TournamentRegistration([
                'id' => $userId,
                'user_id' => $userId,
                'score' => intdiv($userId, 4),
                'time_bonus' => 0,
                'wins' => 0,
            ]);
        }

        $played = [];
        for ($userId = 1; $userId <= 20; $userId += 2) {
            $played[$userId][$userId + 1] = true;
            $played[$userId + 1][$userId] = true;
        }
        for ($userId = 1; $userId <= 20; $userId += 4) {
            $played[$userId][$userId + 2] = true;
            $played[$userId + 2][$userId] = true;
            $played[$userId + 1][$userId + 3] = true;
            $played[$userId + 3][$userId + 1] = true;
        }

        $pairer = new class extends MatchService {
            /**
             * Expose the Swiss pairing helper for this test.
             *
             * @param array<int, \App\Model\Entity\TournamentRegistration> $players Ordered players.
             * @param array<int, array<int, bool>> $played Previously played opponents.
             * @return array<int, array{\App\Model\Entity\TournamentRegistration, \App\Model\Entity\TournamentRegistration}>
             */
            public function pair(array $players, array $played): array
            {
                return $this->pairSwissField($players, $played);
            }
        };
        $pairings = $pairer->pair($players, $played);
        $pairedPlayers = [];
        foreach ($pairings as [$white, $black]) {
            $whiteId = (int)$white->get('user_id');
            $blackId = (int)$black->get('user_id');
            self::assertArrayNotHasKey($blackId, $played[$whiteId] ?? []);
            self::assertArrayNotHasKey($whiteId, $played[$blackId] ?? []);
            $pairedPlayers[] = $whiteId;
            $pairedPlayers[] = $blackId;
        }

        sort($pairedPlayers);
        self::assertSame(range(1, 20), $pairedPlayers);
    }

    public function testSwissPointsAndLegacyScoringRemainSeparate(): void
    {
        $ranking = new RankingService();
        $white = $this->registration(1);
        $black = $this->registration(2);

        $ranking->awardSwiss($white, $black, 'Draw', 50000, 25000, 100000);
        self::assertSame(0.5, $white->points());
        self::assertSame(0.5, $black->points());
        self::assertSame(1.0, $white->bonus());
        self::assertSame(0.5, $black->bonus());

        $legacyWhite = $this->registration(3);
        $legacyBlack = $this->registration(4);
        $ranking->award($legacyWhite, $legacyBlack, 'White_Win', 50000, 25000, 100000);
        self::assertSame(4.0, $legacyWhite->points());
        self::assertSame(0.5, $legacyBlack->points());
    }

    private function registration(int $userId): TournamentRegistration
    {
        return new TournamentRegistration([
            'id' => $userId,
            'user_id' => $userId,
            'score' => 0,
            'time_bonus' => 0,
            'wins' => 0,
            'draws' => 0,
            'losses' => 0,
        ]);
    }
}
