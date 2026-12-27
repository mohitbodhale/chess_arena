<?php
declare(strict_types=1);

namespace App\Service\Tournament;

use App\Model\Entity\TournamentRegistration;

/**
 * The scoring engine behind the live leaderboards.
 *
 * Swiss and round-robin league contests use standard chess scoring; legacy
 * contests retain their original fantasy-style points. League events use
 * Sonneborn-Berger and Buchholz before the remaining tie-breaks.
 */
class RankingService
{
    public const POINTS_WIN = 3.0;
    public const POINTS_DRAW = 1.0;
    public const POINTS_LOSS = 0.0;

    /**
     * The largest time bonus a single game can award.
     */
    public const MAX_TIME_BONUS = 2.0;

    /**
     * The points awarded for a game outcome.
     *
     * @param string $result `White_Win`, `Black_Win` or `Draw`.
     * @return float
     */
    public function basePoints(string $result): float
    {
        return match ($result) {
            'White_Win', 'Black_Win' => self::POINTS_WIN,
            'Draw' => self::POINTS_DRAW,
            default => self::POINTS_LOSS,
        };
    }

    /**
     * The time bonus of a single game.
     *
     * @param int $remainingMillis Milliseconds left on the clock.
     * @param int $baseMillis The starting clock of the game.
     * @return float
     */
    public function timeBonus(int $remainingMillis, int $baseMillis): float
    {
        if ($baseMillis <= 0) {
            return 0.0;
        }

        $ratio = min(1.0, max(0.0, $remainingMillis / $baseMillis));

        return round(self::MAX_TIME_BONUS * $ratio, 1);
    }

    /**
     * The points a single player earns in a single game.
     *
     * @param string $result The game result.
     * @param int $remainingMillis Milliseconds the player had left.
     * @param int $baseMillis The starting clock of the game.
     * @param bool $isWinner Whether the player won the game.
     * @return array{base: float, bonus: float, total: float}
     */
    public function pointsFor(string $result, int $remainingMillis, int $baseMillis, bool $isWinner): array
    {
        $base = $isWinner ? self::POINTS_WIN : ($result === 'Draw' ? self::POINTS_DRAW : self::POINTS_LOSS);
        $bonus = $this->timeBonus($remainingMillis, $baseMillis);

        return [
            'base' => round($base, 1),
            'bonus' => $bonus,
            'total' => round($base + $bonus, 1),
        ];
    }

    /**
     * The points of both players in a finished game.
     *
     * @param string $result `White_Win`, `Black_Win` or `Draw`.
     * @param int $whiteMillis Milliseconds white had left.
     * @param int $blackMillis Milliseconds black had left.
     * @param int $baseMillis The starting clock of the game.
     * @return array{white: array{base: float, bonus: float, total: float}, black: array{base: float, bonus: float, total: float}}
     */
    public function pointsForGame(string $result, int $whiteMillis, int $blackMillis, int $baseMillis): array
    {
        $whiteWon = $result === 'White_Win';
        $blackWon = $result === 'Black_Win';

        return [
            'white' => $this->pointsFor($result, $whiteMillis, $baseMillis, $whiteWon),
            'black' => $this->pointsFor($result, $blackMillis, $baseMillis, $blackWon),
        ];
    }

    /**
     * Add the points of a finished game to the two registrations.
     *
     * @param \App\Model\Entity\TournamentRegistration $white The white player.
     * @param \App\Model\Entity\TournamentRegistration $black The black player.
     * @param string $result `White_Win`, `Black_Win` or `Draw`.
     * @param int $whiteMillis Milliseconds white had left.
     * @param int $blackMillis Milliseconds black had left.
     * @param int $baseMillis The starting clock of the game.
     * @return void
     */
    public function award(
        TournamentRegistration $white,
        TournamentRegistration $black,
        string $result,
        int $whiteMillis,
        int $blackMillis,
        int $baseMillis,
    ): void {
        $points = $this->pointsForGame($result, $whiteMillis, $blackMillis, $baseMillis);

        $this->applyTo(
            $white,
            $points['white'],
            $result === 'White_Win' ? 'win' : ($result === 'Draw' ? 'draw' : 'loss'),
        );
        $this->applyTo(
            $black,
            $points['black'],
            $result === 'Black_Win' ? 'win' : ($result === 'Draw' ? 'draw' : 'loss'),
        );
    }

    /**
     * Award standard chess points for a Swiss game.
     *
     * Time bonus remains a tie-break only and is not added to Swiss points.
     *
     * @param \App\Model\Entity\TournamentRegistration $white The white player.
     * @param \App\Model\Entity\TournamentRegistration $black The black player.
     * @param string $result The game result.
     * @param int $whiteMillis Milliseconds remaining for white.
     * @param int $blackMillis Milliseconds remaining for black.
     * @param int $baseMillis The starting clock in milliseconds.
     * @return void
     */
    public function awardSwiss(
        TournamentRegistration $white,
        TournamentRegistration $black,
        string $result,
        int $whiteMillis,
        int $blackMillis,
        int $baseMillis,
    ): void {
        $whiteBonus = $this->timeBonus($whiteMillis, $baseMillis);
        $blackBonus = $this->timeBonus($blackMillis, $baseMillis);

        $this->applySwissResult(
            $white,
            $result === 'White_Win' ? 1.0 : ($result === 'Draw' ? 0.5 : 0.0),
            $whiteBonus,
            $result === 'White_Win' ? 'win' : ($result === 'Draw' ? 'draw' : 'loss'),
        );
        $this->applySwissResult(
            $black,
            $result === 'Black_Win' ? 1.0 : ($result === 'Draw' ? 0.5 : 0.0),
            $blackBonus,
            $result === 'Black_Win' ? 'win' : ($result === 'Draw' ? 'draw' : 'loss'),
        );
    }

    /**
     * Record a decisive elimination result without awarding points for draws.
     *
     * @param \App\Model\Entity\TournamentRegistration $white The white player.
     * @param \App\Model\Entity\TournamentRegistration $black The black player.
     * @param string $result The decisive result.
     * @return void
     */
    public function awardElimination(
        TournamentRegistration $white,
        TournamentRegistration $black,
        string $result,
    ): void {
        if ($result === 'White_Win') {
            $this->applyEliminationResult($white, true);
            $this->applyEliminationResult($black, false);
        } elseif ($result === 'Black_Win') {
            $this->applyEliminationResult($black, true);
            $this->applyEliminationResult($white, false);
        }
    }

    /**
     * Advance a player who received an elimination bye.
     *
     * @param \App\Model\Entity\TournamentRegistration $registration The advancing player.
     * @return void
     */
    public function awardEliminationBye(TournamentRegistration $registration): void
    {
        $this->applyEliminationResult($registration, true);
    }

    /**
     * Sort the registrations of a contest and stamp the rank on each of them.
     *
     * Points and format-specific tie-breaks decide first; remaining ties use
     * match duration, time bonus, wins, rating and registration id.
     *
     * @param array<int, \App\Model\Entity\TournamentRegistration> $registrations The registrations.
     * @return array<int, \App\Model\Entity\TournamentRegistration> Ranked registrations keyed by rank.
     */
    public function rank(
        array $registrations,
        array $durations = [],
        array $placements = [],
        array $tieBreakScores = [],
    ): array {
        usort($registrations, function (
            TournamentRegistration $a,
            TournamentRegistration $b,
        ) use (
            $durations,
            $placements,
            $tieBreakScores,
        ): int {
            $placementA = $placements[(int)$a->get('user_id')] ?? null;
            $placementB = $placements[(int)$b->get('user_id')] ?? null;
            if ($placementA !== $placementB) {
                if ($placementA === null) {
                    return 1;
                }
                if ($placementB === null) {
                    return -1;
                }

                return $placementA <=> $placementB;
            }

            $byPoints = $b->points() <=> $a->points();
            if ($byPoints !== 0) {
                return $byPoints;
            }

            $userIdA = (int)$a->get('user_id');
            $userIdB = (int)$b->get('user_id');
            foreach (['sonneborn_berger', 'buchholz'] as $tieBreak) {
                $byTieBreak = ($tieBreakScores[$userIdB][$tieBreak] ?? 0.0)
                    <=> ($tieBreakScores[$userIdA][$tieBreak] ?? 0.0);
                if ($byTieBreak !== 0) {
                    return $byTieBreak;
                }
            }

            // Faster completion ranks higher.
            $timeA = $durations[(int)$a->get('id')] ?? null;
            $timeB = $durations[(int)$b->get('id')] ?? null;
            if ($timeA !== null && $timeB !== null) {
                $byTime = $timeA <=> $timeB;
                if ($byTime !== 0) {
                    return $byTime;
                }
            } elseif ($timeA !== null) {
                return -1;
            } elseif ($timeB !== null) {
                return 1;
            }

            $byBonus = $b->bonus() <=> $a->bonus();
            if ($byBonus !== 0) {
                return $byBonus;
            }

            $byWins = (int)$b->get('wins') <=> (int)$a->get('wins');
            if ($byWins !== 0) {
                return $byWins;
            }

            $ratingA = (int)($a->get('user')['rating'] ?? 0);
            $ratingB = (int)($b->get('user')['rating'] ?? 0);
            $byRating = $ratingB <=> $ratingA;
            if ($byRating !== 0) {
                return $byRating;
            }

            return (int)$a->get('id') <=> (int)$b->get('id');
        });

        $ranked = [];
        $rank = 0;
        foreach ($registrations as $registration) {
            $rank++;
            $registration->set('rank', $rank);
            $ranked[$rank] = $registration;
        }

        return $ranked;
    }

    /**
     * Format a duration in seconds as `H:i:s` or `i:s`.
     *
     * @param float $seconds Seconds.
     * @return string
     */
    protected function formatDuration(float $seconds): string
    {
        $total = (int)round($seconds);
        $hours = (int)floor($total / 3600);
        $minutes = (int)floor(($total % 3600) / 60);
        $secs = (int)($total % 60);

        if ($hours > 0) {
            return sprintf('%d:%02d:%02d', $hours, $minutes, $secs);
        }

        return sprintf('%d:%02d', $minutes, $secs);
    }

    /**
     * Explain why player A is ranked above player B.
     *
     * Returns a short human-readable phrase with the actual values, such as
     * "Sonneborn-Berger 3.0 vs 2.5" or "Time 3:12 vs 4:05". Returns null when
     * points decide the order and 'Registration order' for a complete tie.
     *
     * @param \App\Model\Entity\TournamentRegistration $a The higher ranked player.
     * @param \App\Model\Entity\TournamentRegistration $b The lower ranked player.
     * @param array<int, float> $durations Match duration in seconds keyed by registration id.
     * @return string|null
     */
    public function tieBreakBasis(
        TournamentRegistration $a,
        TournamentRegistration $b,
        array $durations = [],
        array $tieBreakScores = [],
    ): ?string {
        $pointsA = $a->points();
        $pointsB = $b->points();
        if ($pointsA !== $pointsB) {
            return null;
        }

        $userIdA = (int)$a->get('user_id');
        $userIdB = (int)$b->get('user_id');
        $tieBreakLabels = [
            'sonneborn_berger' => 'Sonneborn–Berger',
            'buchholz' => 'Buchholz',
        ];
        foreach ($tieBreakLabels as $field => $label) {
            $scoreA = (float)($tieBreakScores[$userIdA][$field] ?? 0.0);
            $scoreB = (float)($tieBreakScores[$userIdB][$field] ?? 0.0);
            if ($scoreA !== $scoreB) {
                return sprintf('%s %.1f vs %.1f', $label, $scoreA, $scoreB);
            }
        }

        $timeA = $durations[(int)$a->get('id')] ?? null;
        $timeB = $durations[(int)$b->get('id')] ?? null;
        if ($timeA !== null && $timeB !== null && $timeA !== $timeB) {
            return sprintf('Time %s vs %s', $this->formatDuration($timeA), $this->formatDuration($timeB));
        }

        $bonusA = $a->bonus();
        $bonusB = $b->bonus();
        if ($bonusA !== $bonusB) {
            return sprintf('Time bonus %s vs %s', number_format($bonusA, 1), number_format($bonusB, 1));
        }

        $winsA = (int)$a->get('wins');
        $winsB = (int)$b->get('wins');
        if ($winsA !== $winsB) {
            return sprintf('Wins %d vs %d', $winsA, $winsB);
        }

        $ratingA = (int)($a->get('user')['rating'] ?? 0);
        $ratingB = (int)($b->get('user')['rating'] ?? 0);
        if ($ratingA !== $ratingB) {
            return sprintf('Rating %d vs %d', $ratingA, $ratingB);
        }

        return 'Registration order';
    }

    /**
     * Apply a single game result to a registration.
     *
     * @param \App\Model\Entity\TournamentRegistration $registration The registration.
     * @param array{base: float, bonus: float, total: float} $points The points earned.
     * @param string $outcome `win`, `draw` or `loss`.
     * @return void
     */
    protected function applyTo(TournamentRegistration $registration, array $points, string $outcome): void
    {
        $field = match ($outcome) {
            'win' => 'wins',
            'draw' => 'draws',
            default => 'losses',
        };

        $registration->set($field, (int)$registration->get($field) + 1);
        $registration->set('score', round($registration->points() + $points['total'], 1));
        $registration->set('time_bonus', round($registration->bonus() + $points['bonus'], 1));
    }

    /**
     * Add a Swiss score and its separate time-bonus tie-break.
     *
     * @param \App\Model\Entity\TournamentRegistration $registration Player registration.
     * @param float $score Standard Swiss score.
     * @param float $bonus Time-bonus tie-break points.
     * @param string $outcome Game outcome.
     * @return void
     */
    protected function applySwissResult(
        TournamentRegistration $registration,
        float $score,
        float $bonus,
        string $outcome,
    ): void {
        $field = match ($outcome) {
            'win' => 'wins',
            'draw' => 'draws',
            default => 'losses',
        };

        $registration->set($field, (int)$registration->get($field) + 1);
        $registration->set('score', round($registration->points() + $score, 1));
        $registration->set('time_bonus', round($registration->bonus() + $bonus, 1));
    }

    /**
     * Count one bracket advancement as a win and one point.
     *
     * @param \App\Model\Entity\TournamentRegistration $registration The player.
     * @param bool $won Whether the player advanced.
     * @return void
     */
    protected function applyEliminationResult(TournamentRegistration $registration, bool $won): void
    {
        if ($won) {
            $registration->set('wins', (int)$registration->get('wins') + 1);
            $registration->set('score', round($registration->points() + 1.0, 1));

            return;
        }

        $registration->set('losses', (int)$registration->get('losses') + 1);
    }
}
