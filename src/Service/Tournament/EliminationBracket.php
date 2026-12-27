<?php
declare(strict_types=1);

namespace App\Service\Tournament;

use InvalidArgumentException;
use RuntimeException;

/**
 * Builds deterministic seeded single-elimination bracket positions.
 */
class EliminationBracket
{
    /**
     * Number of rounds needed to eliminate a field of this size.
     *
     * @param int $playerCount Number of entrants.
     * @return int
     */
    public function roundCount(int $playerCount): int
    {
        if ($playerCount < 2) {
            throw new InvalidArgumentException('An elimination bracket needs at least two players.');
        }

        return (int)ceil(log($playerCount, 2));
    }

    /**
     * Pair seeded entrants into first-round matches and byes.
     *
     * @param array<int, int> $seededPlayerIds Player ids ordered strongest to weakest.
     * @return array<int, array{bracket_position: int, player_ids: array<int, int>}>
     */
    public function firstRound(array $seededPlayerIds): array
    {
        $playerCount = count($seededPlayerIds);
        $roundCount = $this->roundCount($playerCount);
        $bracketSize = 2 ** $roundCount;
        $seedOrder = $this->seedOrder($bracketSize);
        $slots = [];

        foreach ($seedOrder as $position => $seed) {
            $slots[$position + 1] = $seededPlayerIds[$seed - 1] ?? null;
        }

        $pairings = [];
        for ($position = 1; $position <= $bracketSize; $position += 2) {
            $playerIds = array_values(array_filter([
                $slots[$position],
                $slots[$position + 1],
            ], static fn(?int $id): bool => $id !== null));
            if ($playerIds === []) {
                throw new RuntimeException('The first-round bracket contains an empty pairing.');
            }
            $pairings[] = [
                'bracket_position' => intdiv($position + 1, 2),
                'player_ids' => $playerIds,
            ];
        }

        return $pairings;
    }

    /**
     * Pair consecutive advancers from the preceding round.
     *
     * @param array<int, int> $advancers Player ids keyed by prior-round bracket position.
     * @return array<int, array{bracket_position: int, player_ids: array{int, int}}>
     */
    public function nextRound(array $advancers): array
    {
        ksort($advancers);
        $positions = array_keys($advancers);
        $expectedPositions = range(1, count($positions));
        if ($positions !== $expectedPositions || count($positions) < 2 || count($positions) % 2 !== 0) {
            throw new RuntimeException('The completed bracket round does not have a complete set of advancers.');
        }

        $pairings = [];
        for ($index = 0; $index < count($positions); $index += 2) {
            $pairings[] = [
                'bracket_position' => intdiv($positions[$index] + 1, 2),
                'player_ids' => [
                    $advancers[$positions[$index]],
                    $advancers[$positions[$index + 1]],
                ],
            ];
        }

        return $pairings;
    }

    /**
     * Standard 1-vs-last seeded order for a power-of-two bracket.
     *
     * @param int $bracketSize The bracket size.
     * @return array<int, int>
     */
    protected function seedOrder(int $bracketSize): array
    {
        if ($bracketSize < 2 || ($bracketSize & ($bracketSize - 1)) !== 0) {
            throw new InvalidArgumentException('The bracket size must be a power of two greater than one.');
        }

        $order = [1, 2];
        while (count($order) < $bracketSize) {
            $lastSeed = count($order) * 2 + 1;
            $expanded = [];
            foreach ($order as $seed) {
                $expanded[] = $seed;
                $expanded[] = $lastSeed - $seed;
            }
            $order = $expanded;
        }

        return $order;
    }
}
