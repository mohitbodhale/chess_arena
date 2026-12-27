<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Tournament;

use App\Model\Entity\TournamentRegistration;
use App\Service\Tournament\RankingService;
use App\Service\Tournament\RoundRobinSchedule;
use PHPUnit\Framework\TestCase;

class RoundRobinScheduleTest extends TestCase
{
    public function testRoundRobinSchedulePairsEveryPlayerExactlyOnce(): void
    {
        $schedule = new RoundRobinSchedule();

        foreach (range(2, 20) as $playerCount) {
            $played = [];
            $byes = [];
            $colorBalance = array_fill_keys(range(1, $playerCount), 0);
            $roundCount = $schedule->roundCount($playerCount);
            for ($round = 1; $round <= $roundCount; $round++) {
                $pairings = $schedule->pairings(range(1, $playerCount), $round, $colorBalance);
                $roundPlayers = [];
                foreach ($pairings as $pairing) {
                    foreach ($pairing['player_ids'] as $playerId) {
                        self::assertNotContains($playerId, $roundPlayers);
                        $roundPlayers[] = $playerId;
                    }
                    if (count($pairing['player_ids']) === 1) {
                        $byePlayerId = $pairing['player_ids'][0];
                        $byes[$byePlayerId] = ($byes[$byePlayerId] ?? 0) + 1;
                        continue;
                    }

                    [$first, $second] = $pairing['player_ids'];
                    $lowerId = min($first, $second);
                    $higherId = max($first, $second);
                    $played[$lowerId][$higherId] = ($played[$lowerId][$higherId] ?? 0) + 1;
                    $colorBalance[$first]++;
                    $colorBalance[$second]--;
                }
                sort($roundPlayers);
                self::assertSame(range(1, $playerCount), $roundPlayers);
            }

            for ($first = 1; $first <= $playerCount; $first++) {
                for ($second = $first + 1; $second <= $playerCount; $second++) {
                    self::assertSame(1, $played[$first][$second] ?? 0);
                }
            }
            ksort($byes);
            self::assertSame($playerCount % 2 === 0 ? [] : array_fill_keys(range(1, $playerCount), 1), $byes);
            foreach ($colorBalance as $balance) {
                self::assertLessThanOrEqual(1, abs($balance));
            }
        }
    }

    public function testStandingsUseChessTieBreaksBeforeRating(): void
    {
        $registrations = [
            $this->registration(1, 2.0, 3000),
            $this->registration(2, 2.0, 1000),
            $this->registration(3, 2.0, 1800),
        ];

        $ranked = (new RankingService())->rank($registrations, [], [], [
            1 => ['sonneborn_berger' => 3.0, 'buchholz' => 5.0],
            2 => ['sonneborn_berger' => 4.0, 'buchholz' => 1.0],
            3 => ['sonneborn_berger' => 4.0, 'buchholz' => 2.0],
        ]);

        self::assertSame(3, (int)$ranked[1]->get('user_id'));
        self::assertSame(2, (int)$ranked[2]->get('user_id'));
        self::assertSame(1, (int)$ranked[3]->get('user_id'));
    }

    private function registration(int $userId, float $score, int $rating): TournamentRegistration
    {
        return new TournamentRegistration([
            'id' => $userId,
            'user_id' => $userId,
            'score' => $score,
            'time_bonus' => 0,
            'wins' => 0,
            'draws' => 0,
            'losses' => 0,
            'user' => ['rating' => $rating],
        ]);
    }
}
