<?php
declare(strict_types=1);

namespace App\Service\Tournament;

use InvalidArgumentException;

/**
 * Creates a single round of a round-robin tournament.
 */
class RoundRobinSchedule
{
    /**
     * Number of rounds needed for every player to meet every other player.
     *
     * @param int $playerCount Number of entrants.
     * @return int
     */
    public function roundCount(int $playerCount): int
    {
        if ($playerCount < 2) {
            throw new InvalidArgumentException('A round-robin schedule needs at least two players.');
        }

        return $playerCount % 2 === 0 ? $playerCount - 1 : $playerCount;
    }

    /**
     * Pair every player once in the requested round.
     *
     * @param array<int, int> $playerIds Player ids in seed order.
     * @param int $roundNumber One-based round number.
     * @param array<int, int> $colorBalance White wins minus black wins by player.
     * @return array<int, array{bracket_position: int, player_ids: array<int, int>}>
     */
    public function pairings(array $playerIds, int $roundNumber, array $colorBalance = []): array
    {
        $playerCount = count($playerIds);
        $roundCount = $this->roundCount($playerCount);
        if ($roundNumber < 1 || $roundNumber > $roundCount) {
            throw new InvalidArgumentException('The round is outside this round-robin schedule.');
        }
        if (count(array_unique($playerIds)) !== $playerCount || min($playerIds) < 1) {
            throw new InvalidArgumentException('Player ids must be unique positive integers.');
        }

        $entrants = array_values($playerIds);
        if ($playerCount % 2 !== 0) {
            $entrants[] = null;
        }

        $fieldSize = count($entrants);
        $pairCount = intdiv($fieldSize, 2);
        $ring = array_slice($entrants, 1);
        $colorBalance = array_replace(array_fill_keys($playerIds, 0), $colorBalance);
        $pairings = [];
        for ($playerIndex = 1; $playerIndex < $fieldSize; $playerIndex++) {
            $ringIndex = ($playerIndex - 1 - ($roundNumber - 1)) % ($fieldSize - 1);
            if ($ringIndex < 0) {
                $ringIndex += $fieldSize - 1;
            }
            $entrants[$playerIndex] = $ring[$ringIndex];
        }

        for ($index = 0; $index < $pairCount; $index++) {
            $first = $entrants[$index];
            $second = $entrants[$fieldSize - 1 - $index];
            if ($first === null || $second === null) {
                $playerIdsInPairing = [$first ?? $second];
            } else {
                $firstBalance = $colorBalance[$first] ?? 0;
                $secondBalance = $colorBalance[$second] ?? 0;
                $firstWhiteScore = abs($firstBalance + 1) + abs($secondBalance - 1);
                $secondWhiteScore = abs($firstBalance - 1) + abs($secondBalance + 1);
                $firstIsWhite = $firstWhiteScore === $secondWhiteScore
                    ? ($roundNumber + $index) % 2 !== 0
                    : $firstWhiteScore < $secondWhiteScore;
                $playerIdsInPairing = $firstIsWhite
                    ? [$first, $second]
                    : [$second, $first];
                $colorBalance[$playerIdsInPairing[0]] = ($colorBalance[$playerIdsInPairing[0]] ?? 0) + 1;
                $colorBalance[$playerIdsInPairing[1]] = ($colorBalance[$playerIdsInPairing[1]] ?? 0) - 1;
            }

            $pairings[] = [
                'bracket_position' => $index + 1,
                'player_ids' => $playerIdsInPairing,
            ];
        }

        return $pairings;
    }
}
