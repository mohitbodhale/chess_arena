<?php
declare(strict_types=1);

namespace App\Service\Tournament;

use App\Model\Entity\ArenaMatch;
use App\Model\Entity\Tournament;
use App\Model\Entity\TournamentRegistration;
use App\Model\Entity\User;
use App\Service\Chess\ChessEngine;
use Cake\ORM\Locator\LocatorAwareTrait;
use DateTimeInterface;
use RuntimeException;

/**
 * The authoritative game engine behind the arena.
 *
 * The browser runs chess.js for instant feedback, but every move that reaches
 * the server is replayed against the PHP engine. A tampered client can never
 * produce a move that the engine would not accept.
 */
class MatchService
{
    use LocatorAwareTrait;

    private const SWISS_PAIRING_SEARCH_BUDGET = 20000;
    private const MATCH_SLOT_MINUTES = 30;

    /**
     * @var \App\Service\Tournament\EliminationBracket
     */
    protected EliminationBracket $eliminationBracket;

    /**
     * @var \App\Service\Tournament\RoundRobinSchedule
     */
    protected RoundRobinSchedule $roundRobinSchedule;

    /**
     * @var \App\Service\Tournament\RankingService
     */
    protected RankingService $ranking;

    /**
     * Constructor.
     *
     * @param \App\Service\Tournament\RankingService|null $ranking Ranking service.
     */
    public function __construct(
        ?RankingService $ranking = null,
        ?EliminationBracket $eliminationBracket = null,
        ?RoundRobinSchedule $roundRobinSchedule = null,
    ) {
        $this->ranking = $ranking ?? new RankingService();
        $this->eliminationBracket = $eliminationBracket ?? new EliminationBracket();
        $this->roundRobinSchedule = $roundRobinSchedule ?? new RoundRobinSchedule();
    }

    /**
     * Start a contest and pair up the players.
     *
     * @param \App\Model\Entity\Tournament $tournament The contest.
     * @return int The number of matches that were created.
     */
    public function start(Tournament $tournament): int
    {
        if ($tournament->get('status') !== 'Upcoming') {
            return 0;
        }

        if ($tournament->get('tournament_format') === 'swiss') {
            return $this->startSwissRound($tournament, 1, true);
        }
        if ($tournament->get('tournament_format') === 'elimination') {
            return $this->startEliminationRound($tournament, 1, true);
        }
        if ($tournament->get('tournament_format') === 'league_playoffs') {
            return $this->startLeagueRound($tournament, 1, true);
        }

        /** @var \App\Model\Table\TournamentRegistrationsTable $registrations */
        $registrations = $this->getTableLocator()->get('TournamentRegistrations');
        /** @var \App\Model\Table\MatchesTable $matches */
        $matches = $this->getTableLocator()->get('Matches');
        /** @var \App\Model\Table\TournamentsTable $tournaments */
        $tournaments = $this->getTableLocator()->get('Tournaments');

        $players = $registrations->find()
            ->where(['TournamentRegistrations.tournament_id' => $tournament->get('id')])
            ->contain(['Users'])
            ->all()
            ->toList();

        if (count($players) < 2) {
            return 0;
        }

        // Sort by rating so that the strongest players meet first, then shuffle
        // the halves so the first round is not always the same.
        usort($players, fn($a, $b) => (int)($b['user']['rating'] ?? 0) <=> (int)($a['user']['rating'] ?? 0));
        $half = (int)floor(count($players) / 2);
        $top = array_slice($players, 0, $half);
        $bottom = array_slice($players, $half);
        shuffle($top);
        shuffle($bottom);

        $created = 0;
        foreach ($top as $index => $registration) {
            $opponent = $bottom[$index] ?? null;
            if ($opponent === null) {
                continue;
            }

            $white = mt_rand(0, 1) === 1 ? $registration : $opponent;
            $black = $white === $registration ? $opponent : $registration;

            $baseMillis = (int)$tournament->get('base_seconds') * 1000;
            $incrementMillis = (int)$tournament->get('increment_seconds') * 1000;

            $match = $matches->newEntity([
                'tournament_id' => $tournament->get('id'),
                'white_player_id' => $white->get('user_id'),
                'black_player_id' => $black->get('user_id'),
                'result' => 'Pending',
                'termination' => null,
                'status' => 'Pending',
                'fen' => ChessEngine::START_FEN,
                'moves' => [],
                'white_time_ms' => $baseMillis,
                'black_time_ms' => $baseMillis,
                'increment_ms' => $incrementMillis,
                'round_number' => 1,
                'scheduled_at' => $this->scheduleSlot(
                    (int)$white->get('user_id'),
                    (int)$black->get('user_id'),
                    $tournament,
                ),
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            if ($matches->save($match)) {
                $created++;
            }
        }

        $tournament->set('status', 'Live');
        $tournaments->save($tournament);

        return $created;
    }

    /**
     * Reserve the next available half-hour slot for both players.
     *
     * Existing pending games and games already in progress both reserve a
     * window. This makes the reservation global across all contests.
     *
     * @param int $whitePlayerId White player.
     * @param int $blackPlayerId Black player.
     * @param \App\Model\Entity\Tournament $tournament Tournament.
     * @return string SQL datetime for the reserved slot.
     */
    protected function scheduleSlot(int $whitePlayerId, int $blackPlayerId, Tournament $tournament): string
    {
        $matches = $this->getTableLocator()->get('Matches');
        $interval = self::MATCH_SLOT_MINUTES * 60;
        $now = time();
        $tournamentStart = $this->timestamp($tournament->get('start_time')) ?? $now;
        $candidate = $this->roundUpToSlot(max($now, $tournamentStart), $interval);

        $existingMatches = $matches->find()
            ->where([
                'Matches.status IN' => ['Pending', 'Live'],
                'OR' => [
                    'Matches.white_player_id IN' => [$whitePlayerId, $blackPlayerId],
                    'Matches.black_player_id IN' => [$whitePlayerId, $blackPlayerId],
                ],
            ])
            ->all()
            ->toList();

        do {
            $moved = false;
            foreach ($existingMatches as $existingMatch) {
                $existingStart = $this->timestamp($existingMatch->get('scheduled_at'))
                    ?? $this->timestamp($existingMatch->get('started_at'))
                    ?? $this->timestamp($existingMatch->get('created_at'))
                    ?? $now;
                $existingStart = max($existingStart, $now);

                if ($candidate < $existingStart + $interval && $candidate + $interval > $existingStart) {
                    $candidate = $this->roundUpToSlot($existingStart + $interval, $interval);
                    $moved = true;
                }
            }
        } while ($moved);

        return date('Y-m-d H:i:s', $candidate);
    }

    /**
     * Start a pending match when its reserved slot arrives.
     *
     * @param \App\Model\Entity\ArenaMatch $requestedMatch Match to start.
     * @param \App\Model\Entity\User $user Requesting player.
     * @return array{ok: bool, message: string, state: array<string, mixed>}
     */
    public function startScheduledMatch(ArenaMatch $requestedMatch, User $user): array
    {
        $matches = $this->getTableLocator()->get('Matches');

        return $matches->getConnection()->transactional(function () use (
            $matches,
            $requestedMatch,
            $user,
        ): array {
            $match = $matches->find()
                ->where(['Matches.id' => $requestedMatch->get('id')])
                ->epilog('FOR UPDATE')
                ->first();
            if ($match === null) {
                return [
                    'ok' => false,
                    'message' => 'The match could not be found.',
                    'state' => [],
                ];
            }

            $userId = (int)$user->get('id');
            if (
                (int)$match->get('white_player_id') !== $userId
                && (int)$match->get('black_player_id') !== $userId
            ) {
                return [
                    'ok' => false,
                    'message' => 'You are not a player of this match.',
                    'state' => $this->state($match),
                ];
            }

            if ($match->get('status') === 'Live') {
                return [
                    'ok' => true,
                    'message' => 'The match is already underway.',
                    'state' => $this->state($match),
                ];
            }
            if ($match->get('status') !== 'Pending') {
                return [
                    'ok' => false,
                    'message' => 'This match is already finished.',
                    'state' => $this->state($match),
                ];
            }

            $scheduledAt = $this->timestamp($match->get('scheduled_at'));
            if ($scheduledAt === null) {
                return [
                    'ok' => false,
                    'message' => 'This match does not have a scheduled time yet.',
                    'state' => $this->state($match),
                ];
            }
            if (time() < $scheduledAt) {
                return [
                    'ok' => false,
                    'message' => 'You can start this match at its scheduled time.',
                    'state' => $this->state($match),
                ];
            }

            $match->set('status', 'Live');
            $match->set('started_at', date('Y-m-d H:i:s'));
            $matches->saveOrFail($match);

            return [
                'ok' => true,
                'message' => 'The match has started.',
                'state' => $this->state($match),
            ];
        });
    }

    /**
     * Round a timestamp up to the next slot boundary.
     *
     * @param int $timestamp Timestamp to round.
     * @param int $interval Slot length in seconds.
     * @return int Rounded timestamp.
     */
    protected function roundUpToSlot(int $timestamp, int $interval): int
    {
        return intdiv($timestamp + $interval - 1, $interval) * $interval;
    }

    /**
     * Convert a database or ORM datetime to a timestamp.
     *
     * @param mixed $value Date value.
     * @return int|null
     */
    protected function timestamp(mixed $value): ?int
    {
        if ($value instanceof DateTimeInterface) {
            return $value->getTimestamp();
        }
        if (is_string($value) && $value !== '') {
            $timestamp = strtotime($value);

            return $timestamp === false ? null : $timestamp;
        }

        return null;
    }

    /**
     * Start the first round of a single-elimination bracket.
     *
     * @param \App\Model\Entity\Tournament $requestedTournament The tournament.
     * @param int $roundNumber The round to create.
     * @param bool $firstRound Whether this is the initial round.
     * @return int Number of matches created.
     */
    protected function startEliminationRound(
        Tournament $requestedTournament,
        int $roundNumber,
        bool $firstRound,
    ): int {
        /** @var \App\Model\Table\TournamentsTable $tournaments */
        $tournaments = $this->getTableLocator()->get('Tournaments');
        $matches = $this->getTableLocator()->get('Matches');
        $byes = $this->getTableLocator()->get('TournamentByes');
        $registrations = $this->getTableLocator()->get('TournamentRegistrations');
        $connection = $tournaments->getConnection();

        return $connection->transactional(function () use (
            $requestedTournament,
            $roundNumber,
            $firstRound,
            $tournaments,
            $matches,
            $byes,
            $registrations,
        ): int {
            $tournament = $tournaments->find()
                ->where(['Tournaments.id' => $requestedTournament->get('id')])
                ->epilog('FOR UPDATE')
                ->first();
            if ($tournament === null) {
                throw new RuntimeException('The tournament could not be found.');
            }
            if (
                ($firstRound && $tournament->get('status') !== 'Upcoming')
                || (!$firstRound && $tournament->get('status') !== 'Live')
                || $roundNumber > (int)$tournament->get('total_rounds')
            ) {
                return 0;
            }

            $existingRound = $matches->find()
                ->where([
                    'tournament_id' => $tournament->get('id'),
                    'round_number' => $roundNumber,
                ])
                ->count();
            $existingByes = $byes->find()
                ->where([
                    'tournament_id' => $tournament->get('id'),
                    'round_number' => $roundNumber,
                ])
                ->count();
            if ($existingRound > 0 || $existingByes > 0) {
                return 0;
            }

            if (!$firstRound) {
                $progress = $this->roundProgress($tournament);
                if (
                    $progress['current_round'] !== $roundNumber - 1
                    || !$progress['rounds'][$roundNumber - 1]['complete']
                ) {
                    return 0;
                }
            }

            $players = $registrations->find()
                ->where(['TournamentRegistrations.tournament_id' => $tournament->get('id')])
                ->contain(['Users'])
                ->all()
                ->toList();
            if (count($players) < 2) {
                return 0;
            }

            if (
                !$firstRound
                && $roundNumber === (int)$tournament->get('total_rounds')
                && count($players) >= 4
            ) {
                return $this->startEliminationFinals($tournament, $roundNumber);
            }

            if ($firstRound) {
                usort($players, static function (TournamentRegistration $a, TournamentRegistration $b): int {
                    $byRating = (int)($b->get('user')['rating'] ?? 0) <=> (int)($a->get('user')['rating'] ?? 0);

                    return $byRating !== 0 ? $byRating : (int)$a->get('id') <=> (int)$b->get('id');
                });
                $playerIds = array_map(
                    static fn(TournamentRegistration $registration): int => (int)$registration->get('user_id'),
                    $players,
                );
                $rounds = $this->eliminationBracket->roundCount(count($players));
                $tournament->set('total_rounds', $rounds);
                $roundPairings = $this->eliminationBracket->firstRound($playerIds);
                $registrationByUser = [];
                foreach ($players as $registration) {
                    $registrationByUser[(int)$registration->get('user_id')] = $registration;
                }

                $created = 0;
                foreach ($roundPairings as $pairing) {
                    if (count($pairing['player_ids']) === 1) {
                        $userId = $pairing['player_ids'][0];
                        $bye = $byes->newEntity([
                            'tournament_id' => $tournament->get('id'),
                            'user_id' => $userId,
                            'round_number' => 1,
                            'points_awarded' => 1.0,
                            'bracket_position' => $pairing['bracket_position'],
                        ]);
                        $byes->saveOrFail($bye);
                        $this->ranking->awardEliminationBye($registrationByUser[$userId]);
                        $registrations->saveOrFail($registrationByUser[$userId]);

                        continue;
                    }

                    $this->createEliminationMatch(
                        $tournament,
                        1,
                        $pairing['bracket_position'],
                        $pairing['player_ids'],
                    );
                    $created++;
                }

                $tournament->set('status', 'Live');
                $tournaments->saveOrFail($tournament);

                return $created;
            }

            $advancers = $this->eliminationAdvancers($tournament, $roundNumber - 1);
            $created = 0;
            foreach ($this->eliminationBracket->nextRound($advancers) as $pairing) {
                $this->createEliminationMatch(
                    $tournament,
                    $roundNumber,
                    $pairing['bracket_position'],
                    $pairing['player_ids'],
                );
                $created++;
            }

            return $created;
        });
    }

    /**
     * Persist one scheduled elimination game.
     *
     * @param \App\Model\Entity\Tournament $tournament Tournament.
     * @param int $roundNumber Round.
     * @param int $bracketPosition Position in this round.
     * @param array{int, int} $playerIds The two players.
     * @param bool $isTiebreak Whether this is a drawn-game playoff.
     * @param int|null $tiebreakForMatchId The original bracket game.
     * @param bool $isThirdPlace Whether this is the third-place playoff.
     * @return \App\Model\Entity\ArenaMatch
     */
    protected function createEliminationMatch(
        Tournament $tournament,
        int $roundNumber,
        int $bracketPosition,
        array $playerIds,
        bool $isTiebreak = false,
        ?int $tiebreakForMatchId = null,
        bool $randomizeColors = true,
        bool $isThirdPlace = false,
    ): ArenaMatch {
        /** @var \App\Model\Table\MatchesTable $matches */
        $matches = $this->getTableLocator()->get('Matches');
        if ($randomizeColors && mt_rand(0, 1) === 1) {
            $playerIds = [$playerIds[1], $playerIds[0]];
        }
        $now = date('Y-m-d H:i:s');
        $baseMillis = (int)$tournament->get('base_seconds') * 1000;
        $match = $matches->newEntity([
            'tournament_id' => $tournament->get('id'),
            'white_player_id' => $playerIds[0],
            'black_player_id' => $playerIds[1],
            'result' => 'Pending',
            'termination' => null,
            'status' => 'Pending',
            'fen' => ChessEngine::START_FEN,
            'moves' => [],
            'white_time_ms' => $baseMillis,
            'black_time_ms' => $baseMillis,
            'increment_ms' => (int)$tournament->get('increment_seconds') * 1000,
            'round_number' => $roundNumber,
            'bracket_position' => $bracketPosition,
            'is_tiebreak' => $isTiebreak,
            'is_third_place' => $isThirdPlace,
            'tiebreak_for_match_id' => $tiebreakForMatchId,
            'scheduled_at' => $this->scheduleSlot($playerIds[0], $playerIds[1], $tournament),
            'created_at' => $now,
        ]);

        return $matches->saveOrFail($match);
    }

    /**
     * Start or advance a round-robin stage or its seeded playoffs.
     *
     * @param \App\Model\Entity\Tournament $requestedTournament Tournament.
     * @param int $roundNumber Round to create.
     * @param bool $firstRound Whether this starts the tournament.
     * @return int Number of games created.
     */
    protected function startLeagueRound(
        Tournament $requestedTournament,
        int $roundNumber,
        bool $firstRound,
    ): int {
        $tournaments = $this->getTableLocator()->get('Tournaments');
        $matches = $this->getTableLocator()->get('Matches');
        $registrations = $this->getTableLocator()->get('TournamentRegistrations');
        $byes = $this->getTableLocator()->get('TournamentByes');

        return $tournaments->getConnection()->transactional(function () use (
            $requestedTournament,
            $roundNumber,
            $firstRound,
            $tournaments,
            $matches,
            $registrations,
            $byes,
        ): int {
            $tournament = $tournaments->find()
                ->where(['Tournaments.id' => $requestedTournament->get('id')])
                ->epilog('FOR UPDATE')
                ->first();
            if ($tournament === null) {
                throw new RuntimeException('The tournament could not be found.');
            }
            if (
                ($firstRound && $tournament->get('status') !== 'Upcoming')
                || (!$firstRound && $tournament->get('status') !== 'Live')
            ) {
                return 0;
            }

            $existingMatches = $matches->find()
                ->where([
                    'tournament_id' => $tournament->get('id'),
                    'round_number' => $roundNumber,
                ])
                ->count();
            $existingByes = $byes->find()
                ->where([
                    'tournament_id' => $tournament->get('id'),
                    'round_number' => $roundNumber,
                ])
                ->count();
            if ($existingMatches > 0 || $existingByes > 0) {
                return 0;
            }
            if (!$firstRound) {
                $progress = $this->roundProgress($tournament);
                if (
                    $progress['current_round'] !== $roundNumber - 1
                    || !$progress['rounds'][$roundNumber - 1]['complete']
                ) {
                    return 0;
                }
            }

            $players = $registrations->find()
                ->where(['TournamentRegistrations.tournament_id' => $tournament->get('id')])
                ->contain(['Users'])
                ->all()
                ->toList();
            $playerCount = count($players);
            if ($playerCount < 2) {
                return 0;
            }

            $leagueRounds = $this->roundRobinSchedule->roundCount($playerCount);
            if ($firstRound) {
                $totalRounds = $leagueRounds + ($playerCount >= 4 ? 2 : 0);
                $tournament->set('total_rounds', $totalRounds);
                $tournament->set('status', 'Live');
            }
            if ($roundNumber > (int)$tournament->get('total_rounds')) {
                return 0;
            }

            if ($roundNumber <= $leagueRounds) {
                usort($players, static function (TournamentRegistration $a, TournamentRegistration $b): int {
                    $byRating = (int)($b->get('user')['rating'] ?? 0) <=> (int)($a->get('user')['rating'] ?? 0);

                    return $byRating !== 0 ? $byRating : (int)$a->get('id') <=> (int)$b->get('id');
                });
                $playerIds = array_map(
                    static fn(TournamentRegistration $registration): int => (int)$registration->get('user_id'),
                    $players,
                );
                $registrationByUser = [];
                $colorBalance = array_fill_keys($playerIds, 0);
                foreach ($players as $registration) {
                    $registrationByUser[(int)$registration->get('user_id')] = $registration;
                }
                $previousMatches = $matches->find()
                    ->select(['white_player_id', 'black_player_id'])
                    ->where([
                        'tournament_id' => $tournament->get('id'),
                        'round_number <' => $roundNumber,
                        'is_tiebreak' => false,
                        'is_third_place' => false,
                    ])
                    ->all();
                foreach ($previousMatches as $previousMatch) {
                    $whiteId = (int)$previousMatch->get('white_player_id');
                    $blackId = (int)$previousMatch->get('black_player_id');
                    $colorBalance[$whiteId]++;
                    $colorBalance[$blackId]--;
                }

                $created = 0;
                $roundPairings = $this->roundRobinSchedule->pairings(
                    $playerIds,
                    $roundNumber,
                    $colorBalance,
                );
                foreach ($roundPairings as $pairing) {
                    if (count($pairing['player_ids']) === 1) {
                        $userId = $pairing['player_ids'][0];
                        $bye = $byes->newEntity([
                            'tournament_id' => $tournament->get('id'),
                            'user_id' => $userId,
                            'round_number' => $roundNumber,
                            'points_awarded' => 0.5,
                            'bracket_position' => $pairing['bracket_position'],
                        ]);
                        $byes->saveOrFail($bye);
                        $registration = $registrationByUser[$userId];
                        $registration->set('score', round($registration->points() + 0.5, 1));
                        $registrations->saveOrFail($registration);

                        continue;
                    }

                    $this->createEliminationMatch(
                        $tournament,
                        $roundNumber,
                        $pairing['bracket_position'],
                        $pairing['player_ids'],
                        false,
                        null,
                        false,
                    );
                    $created++;
                }
            } elseif ($roundNumber === $leagueRounds + 1 && $playerCount >= 4) {
                $standings = (new TournamentService())->standings((int)$tournament->get('id'));
                $seeded = array_slice(array_values($standings), 0, 4);
                if (count($seeded) !== 4) {
                    throw new RuntimeException('The league playoffs need four ranked players.');
                }

                $semifinals = [
                    [(int)$seeded[0]->get('user_id'), (int)$seeded[3]->get('user_id')],
                    [(int)$seeded[1]->get('user_id'), (int)$seeded[2]->get('user_id')],
                ];
                foreach ($semifinals as $position => $playerIds) {
                    $this->createEliminationMatch(
                        $tournament,
                        $roundNumber,
                        $position + 1,
                        $playerIds,
                        false,
                        null,
                        true,
                    );
                }
                $created = count($semifinals);
            } elseif ($roundNumber === $leagueRounds + 2 && $playerCount >= 4) {
                $semifinals = $matches->find()
                    ->where([
                        'tournament_id' => $tournament->get('id'),
                        'round_number' => $roundNumber - 1,
                        'is_tiebreak' => false,
                        'is_third_place' => false,
                    ])
                    ->orderBy(['bracket_position' => 'ASC'])
                    ->all()
                    ->toList();
                if (count($semifinals) !== 2) {
                    throw new RuntimeException('The league semifinals must contain exactly two games.');
                }

                $finalists = [];
                $thirdPlaceContenders = [];
                foreach ($semifinals as $semifinal) {
                    $decisiveMatch = $this->decisiveEliminationMatch($semifinal);
                    $finalists[] = $this->eliminationWinnerId($decisiveMatch);
                    $thirdPlaceContenders[] = $this->eliminationLoserId($decisiveMatch);
                }
                $this->createEliminationMatch($tournament, $roundNumber, 1, $finalists);
                $this->createEliminationMatch(
                    $tournament,
                    $roundNumber,
                    2,
                    $thirdPlaceContenders,
                    false,
                    null,
                    true,
                    true,
                );
                $created = 2;
            } else {
                return 0;
            }

            if ($firstRound) {
                $tournaments->saveOrFail($tournament);
            }

            return $created;
        });
    }

    /**
     * Create the championship final and a playoff between the semifinal losers.
     *
     * @param \App\Model\Entity\Tournament $tournament Tournament.
     * @param int $roundNumber Final round.
     * @return int Number of matches created.
     */
    protected function startEliminationFinals(Tournament $tournament, int $roundNumber): int
    {
        $matches = $this->getTableLocator()->get('Matches');
        $semifinals = $matches->find()
            ->where([
                'tournament_id' => $tournament->get('id'),
                'round_number' => $roundNumber - 1,
                'is_tiebreak' => false,
                'is_third_place' => false,
            ])
            ->orderBy(['bracket_position' => 'ASC'])
            ->all()
            ->toList();
        if (count($semifinals) !== 2) {
            throw new RuntimeException('The semifinal round must have exactly two completed matches.');
        }

        $finalists = [];
        $thirdPlaceContenders = [];
        foreach ($semifinals as $semifinal) {
            $decisiveMatch = $this->decisiveEliminationMatch($semifinal);
            $finalists[] = $this->eliminationWinnerId($decisiveMatch);
            $thirdPlaceContenders[] = $this->eliminationLoserId($decisiveMatch);
        }

        $this->createEliminationMatch($tournament, $roundNumber, 1, $finalists);
        $this->createEliminationMatch($tournament, $roundNumber, 2, $thirdPlaceContenders, false, null, true, true);

        return 2;
    }

    /**
     * Resolve a drawn elimination game to its decisive tiebreak.
     *
     * @param \App\Model\Entity\ArenaMatch $match The original bracket game.
     * @return \App\Model\Entity\ArenaMatch The decisive game.
     */
    protected function decisiveEliminationMatch(ArenaMatch $match): ArenaMatch
    {
        if ($match->get('result') !== 'Draw') {
            return $match;
        }

        $decisiveMatch = $this->getTableLocator()->get('Matches')->find()
            ->where([
                'tiebreak_for_match_id' => $match->get('id'),
                'result IN' => ['White_Win', 'Black_Win'],
            ])
            ->orderBy(['id' => 'DESC'])
            ->first();
        if ($decisiveMatch === null) {
            throw new RuntimeException('A drawn elimination match is missing its decisive tiebreak.');
        }

        return $decisiveMatch;
    }

    /**
     * Get the player who won a decisive elimination match.
     *
     * @param \App\Model\Entity\ArenaMatch $match The decisive game.
     * @return int User id.
     */
    protected function eliminationWinnerId(ArenaMatch $match): int
    {
        return match ($match->get('result')) {
            'White_Win' => (int)$match->get('white_player_id'),
            'Black_Win' => (int)$match->get('black_player_id'),
            default => throw new RuntimeException('An elimination match has no decisive winner.'),
        };
    }

    /**
     * Get the player who lost a decisive elimination match.
     *
     * @param \App\Model\Entity\ArenaMatch $match The decisive game.
     * @return int User id.
     */
    protected function eliminationLoserId(ArenaMatch $match): int
    {
        return match ($match->get('result')) {
            'White_Win' => (int)$match->get('black_player_id'),
            'Black_Win' => (int)$match->get('white_player_id'),
            default => throw new RuntimeException('An elimination match has no decisive loser.'),
        };
    }

    /**
     * Start or advance a Swiss tournament round.
     *
     * @param \App\Model\Entity\Tournament $requestedTournament The tournament.
     * @param int $roundNumber The round to create.
     * @param bool $firstRound Whether this starts the tournament.
     * @return int Number of matches created.
     */
    protected function startSwissRound(Tournament $requestedTournament, int $roundNumber, bool $firstRound): int
    {
        /** @var \App\Model\Table\TournamentsTable $tournaments */
        $tournaments = $this->getTableLocator()->get('Tournaments');
        $connection = $tournaments->getConnection();

        return $connection->transactional(function () use (
            $tournaments,
            $requestedTournament,
            $roundNumber,
            $firstRound,
        ): int {
            $tournament = $tournaments->find()
                ->where(['Tournaments.id' => $requestedTournament->get('id')])
                ->epilog('FOR UPDATE')
                ->first();
            if ($tournament === null) {
                throw new RuntimeException('The tournament could not be found.');
            }

            if (
                ($firstRound && $tournament->get('status') !== 'Upcoming')
                || (!$firstRound && $tournament->get('status') !== 'Live')
            ) {
                return 0;
            }

            $existingRound = $this->getTableLocator()->get('Matches')->find()
                ->where([
                    'tournament_id' => $tournament->get('id'),
                    'round_number' => $roundNumber,
                ])
                ->count();
            if ($existingRound > 0) {
                return 0;
            }

            if (!$firstRound) {
                $progress = $this->roundProgress($tournament);
                if (
                    $progress['current_round'] !== $roundNumber - 1
                    || !$progress['rounds'][$roundNumber - 1]['complete']
                ) {
                    return 0;
                }
            }

            /** @var \App\Model\Table\TournamentRegistrationsTable $registrations */
            $registrations = $this->getTableLocator()->get('TournamentRegistrations');
            $players = $registrations->find()
                ->where(['TournamentRegistrations.tournament_id' => $tournament->get('id')])
                ->contain(['Users'])
                ->all()
                ->toList();

            if (count($players) < 2) {
                return 0;
            }

            if ($firstRound) {
                $tournament->set('total_rounds', max(1, (int)ceil(log(count($players), 2))));
            }

            $created = $this->createSwissRound($tournament, $players, $roundNumber);
            if ($created === 0) {
                return 0;
            }

            $tournament->set('status', 'Live');
            $tournaments->saveOrFail($tournament);

            return $created;
        });
    }

    /**
     * Pair the field and persist matches and any required bye.
     *
     * @param \App\Model\Entity\Tournament $tournament The tournament.
     * @param array<int, \App\Model\Entity\TournamentRegistration> $players Registered players.
     * @param int $roundNumber The round.
     * @return int Number of matches created.
     */
    protected function createSwissRound(Tournament $tournament, array $players, int $roundNumber): int
    {
        /** @var \App\Model\Table\MatchesTable $matches */
        $matches = $this->getTableLocator()->get('Matches');
        /** @var \App\Model\Table\TournamentRegistrationsTable $registrations */
        $registrations = $this->getTableLocator()->get('TournamentRegistrations');
        /** @var \App\Model\Table\TournamentByesTable $byes */
        $byes = $this->getTableLocator()->get('TournamentByes');

        usort($players, static function (TournamentRegistration $a, TournamentRegistration $b): int {
            $byPoints = $b->points() <=> $a->points();
            if ($byPoints !== 0) {
                return $byPoints;
            }
            $byBonus = $b->bonus() <=> $a->bonus();
            if ($byBonus !== 0) {
                return $byBonus;
            }
            $byWins = (int)$b->get('wins') <=> (int)$a->get('wins');
            if ($byWins !== 0) {
                return $byWins;
            }
            $byRating = (int)($b->get('user')['rating'] ?? 0) <=> (int)($a->get('user')['rating'] ?? 0);
            if ($byRating !== 0) {
                return $byRating;
            }

            return (int)$a->get('id') <=> (int)$b->get('id');
        });

        $played = [];
        $whiteCounts = [];
        $blackCounts = [];
        $previousMatches = $matches->find()
            ->select(['white_player_id', 'black_player_id'])
            ->where(['tournament_id' => $tournament->get('id')])
            ->all();
        foreach ($previousMatches as $previousMatch) {
            $whiteId = (int)$previousMatch->get('white_player_id');
            $blackId = (int)$previousMatch->get('black_player_id');
            $played[$whiteId][$blackId] = true;
            $played[$blackId][$whiteId] = true;
            $whiteCounts[$whiteId] = ($whiteCounts[$whiteId] ?? 0) + 1;
            $blackCounts[$blackId] = ($blackCounts[$blackId] ?? 0) + 1;
        }

        if (count($players) % 2 !== 0) {
            $priorByes = $byes->find()
                ->select(['user_id'])
                ->where(['tournament_id' => $tournament->get('id')])
                ->all()
                ->extract('user_id')
                ->map(static fn($userId): int => (int)$userId)
                ->toList();
            $priorByeIds = array_fill_keys($priorByes, true);
            $byeIndex = null;
            for ($index = count($players) - 1; $index >= 0; $index--) {
                if (!isset($priorByeIds[(int)$players[$index]->get('user_id')])) {
                    $byeIndex = $index;
                    break;
                }
            }
            if ($byeIndex === null) {
                $byeIndex = count($players) - 1;
            }

            /** @var \App\Model\Entity\TournamentRegistration $byePlayer */
            $byePlayer = $players[$byeIndex];
            $bye = $byes->newEntity([
                'tournament_id' => $tournament->get('id'),
                'user_id' => $byePlayer->get('user_id'),
                'round_number' => $roundNumber,
                'points_awarded' => 1.0,
            ]);
            $byes->saveOrFail($bye);
            $byePlayer->set('score', round($byePlayer->points() + 1.0, 1));
            $registrations->saveOrFail($byePlayer);
            array_splice($players, $byeIndex, 1);
        }

        $pairings = $this->pairSwissField($players, $played);
        $baseMillis = (int)$tournament->get('base_seconds') * 1000;
        $incrementMillis = (int)$tournament->get('increment_seconds') * 1000;
        $created = 0;
        foreach ($pairings as [$first, $second]) {
            $firstId = (int)$first->get('user_id');
            $secondId = (int)$second->get('user_id');
            $firstBalance = ($whiteCounts[$firstId] ?? 0) - ($blackCounts[$firstId] ?? 0);
            $secondBalance = ($whiteCounts[$secondId] ?? 0) - ($blackCounts[$secondId] ?? 0);
            if ($firstBalance === $secondBalance) {
                $white = mt_rand(0, 1) === 1 ? $first : $second;
            } else {
                $white = $firstBalance < $secondBalance ? $first : $second;
            }
            $black = $white === $first ? $second : $first;

            $now = date('Y-m-d H:i:s');
            $match = $matches->newEntity([
                'tournament_id' => $tournament->get('id'),
                'white_player_id' => $white->get('user_id'),
                'black_player_id' => $black->get('user_id'),
                'result' => 'Pending',
                'termination' => null,
                'status' => 'Pending',
                'fen' => ChessEngine::START_FEN,
                'moves' => [],
                'white_time_ms' => $baseMillis,
                'black_time_ms' => $baseMillis,
                'increment_ms' => $incrementMillis,
                'round_number' => $roundNumber,
                'scheduled_at' => $this->scheduleSlot(
                    (int)$white->get('user_id'),
                    (int)$black->get('user_id'),
                    $tournament,
                ),
                'created_at' => $now,
            ]);
            $matches->saveOrFail($match);
            $created++;
        }

        return $created;
    }

    /**
     * Pair players in score order, avoiding opponents from earlier rounds.
     *
     * @param array<int, \App\Model\Entity\TournamentRegistration> $players Ordered player registrations.
     * @param array<int, array<int, bool>> $played Opponent lookup by user id.
     * @return array<int, array{\App\Model\Entity\TournamentRegistration, \App\Model\Entity\TournamentRegistration}>
     */
    protected function pairSwissField(array $players, array $played): array
    {
        $pairings = [];
        $playerCount = count($players);
        while ($playerCount > 16) {
            $first = array_shift($players);
            $opponentIndex = null;
            foreach ($players as $index => $candidate) {
                if (!isset($played[(int)$first->get('user_id')][(int)$candidate->get('user_id')])) {
                    $opponentIndex = $index;
                    break;
                }
            }

            if ($opponentIndex === null) {
                $opponentIndex = 0;
            }

            $opponent = $players[$opponentIndex];
            array_splice($players, $opponentIndex, 1);
            $pairings[] = [$first, $opponent];
            $playerCount -= 2;
        }

        $searchBudget = self::SWISS_PAIRING_SEARCH_BUDGET;
        $tailPairings = $this->pairSwissTail($players, $played, $searchBudget);
        if ($tailPairings === null) {
            $tailPairings = $this->pairSwissTailAllowingRematches($players, $played);
        }

        return array_merge($pairings, $tailPairings);
    }

    /**
     * Search the final small group for a complete no-rematch matching.
     *
     * @param array<int, \App\Model\Entity\TournamentRegistration> $players Ordered registrations.
     * @param array<int, array<int, bool>> $played Previously played opponents.
     * @return array<int, array{\App\Model\Entity\TournamentRegistration, \App\Model\Entity\TournamentRegistration}>|null
     */
    protected function pairSwissTail(array $players, array $played, int &$searchBudget): ?array
    {
        if ($players === []) {
            return [];
        }
        if ($searchBudget <= 0) {
            return null;
        }
        $searchBudget--;

        $first = array_shift($players);
        foreach ($players as $index => $candidate) {
            if (isset($played[(int)$first->get('user_id')][(int)$candidate->get('user_id')])) {
                continue;
            }

            $remaining = $players;
            array_splice($remaining, $index, 1);
            $tail = $this->pairSwissTail($remaining, $played, $searchBudget);
            if ($tail !== null) {
                array_unshift($tail, [$first, $candidate]);

                return $tail;
            }
        }

        return null;
    }

    /**
     * Keep a Swiss round moving if the remaining field has no perfect
     * no-rematch matching; choose the smallest score-gap opponent available.
     *
     * @param array<int, \App\Model\Entity\TournamentRegistration> $players Ordered registrations.
     * @param array<int, array<int, bool>> $played Previously played opponents.
     * @return array<int, array{\App\Model\Entity\TournamentRegistration, \App\Model\Entity\TournamentRegistration}>
     */
    protected function pairSwissTailAllowingRematches(array $players, array $played): array
    {
        $pairings = [];
        while ($players !== []) {
            $first = array_shift($players);
            $opponentIndex = null;
            foreach ($players as $index => $candidate) {
                if (!isset($played[(int)$first->get('user_id')][(int)$candidate->get('user_id')])) {
                    $opponentIndex = $index;
                    break;
                }
            }
            if ($opponentIndex === null) {
                $opponentIndex = 0;
            }

            $opponent = $players[$opponentIndex];
            array_splice($players, $opponentIndex, 1);
            $pairings[] = [$first, $opponent];
        }

        return $pairings;
    }

    /**
     * Round completion, progress and settlement readiness.
     *
     * @param \App\Model\Entity\Tournament $tournament The tournament.
     * @return array{current_round: int, total_rounds: int, rounds: array<int, array<string, int|bool>>, can_settle: bool}
     */
    public function roundProgress(Tournament $tournament): array
    {
        $storedTournament = $this->getTableLocator()->get('Tournaments')->find()
            ->select(['total_rounds'])
            ->where(['Tournaments.id' => $tournament->get('id')])
            ->first();
        $totalRounds = max(1, (int)($storedTournament?->get('total_rounds') ?? $tournament->get('total_rounds')));
        $rounds = [];
        for ($roundNumber = 1; $roundNumber <= $totalRounds; $roundNumber++) {
            $rounds[$roundNumber] = [
                'matches' => 0,
                'completed' => 0,
                'byes' => 0,
                'complete' => false,
            ];
        }

        $matchRows = $this->getTableLocator()->get('Matches')->find()
            ->select(['round_number', 'status'])
            ->where(['tournament_id' => $tournament->get('id')])
            ->all();
        foreach ($matchRows as $match) {
            $roundNumber = (int)$match->get('round_number');
            if (!isset($rounds[$roundNumber])) {
                continue;
            }
            $rounds[$roundNumber]['matches']++;
            if ($match->get('status') === 'Completed') {
                $rounds[$roundNumber]['completed']++;
            }
        }

        $byeRows = $this->getTableLocator()->get('TournamentByes')->find()
            ->select(['round_number'])
            ->where(['tournament_id' => $tournament->get('id')])
            ->all();
        foreach ($byeRows as $bye) {
            $roundNumber = (int)$bye->get('round_number');
            if (isset($rounds[$roundNumber])) {
                $rounds[$roundNumber]['byes']++;
            }
        }

        $currentRound = 0;
        $allRoundsComplete = true;
        foreach ($rounds as $roundNumber => &$round) {
            if ($round['matches'] > 0 || $round['byes'] > 0) {
                $currentRound = $roundNumber;
            } else {
                $allRoundsComplete = false;
            }
            $round['complete'] = $round['matches'] === $round['completed']
                && ($round['matches'] > 0 || $round['byes'] > 0);
            if (!$round['complete']) {
                $allRoundsComplete = false;
            }
        }
        unset($round);

        return [
            'current_round' => $currentRound,
            'total_rounds' => $totalRounds,
            'rounds' => $rounds,
            'can_settle' => $allRoundsComplete && $currentRound === $totalRounds,
        ];
    }

    /**
     * Resolve completed elimination matches into the next-round entrants.
     *
     * @param \App\Model\Entity\Tournament $tournament The tournament.
     * @param int $roundNumber Completed round.
     * @return array<int, int> Advancing user ids keyed by bracket position.
     */
    protected function eliminationAdvancers(Tournament $tournament, int $roundNumber): array
    {
        $matches = $this->getTableLocator()->get('Matches');
        $byes = $this->getTableLocator()->get('TournamentByes');
        $advancers = [];

        foreach ($byes->find()
            ->select(['user_id', 'bracket_position'])
            ->where([
                'tournament_id' => $tournament->get('id'),
                'round_number' => $roundNumber,
            ])
            ->all() as $bye
        ) {
            $advancers[(int)$bye->get('bracket_position')] = (int)$bye->get('user_id');
        }

        $roundMatches = $matches->find()
            ->where([
                'tournament_id' => $tournament->get('id'),
                'round_number' => $roundNumber,
                'is_tiebreak' => false,
                'is_third_place' => false,
            ])
            ->orderBy(['bracket_position' => 'ASC'])
            ->all();
        foreach ($roundMatches as $roundMatch) {
            $decisiveMatch = $this->decisiveEliminationMatch($roundMatch);
            $winnerId = $this->eliminationWinnerId($decisiveMatch);
            $advancers[(int)$roundMatch->get('bracket_position')] = $winnerId;
        }

        ksort($advancers);

        return $advancers;
    }

    /**
     * Start or continue a tiebreak after a knockout game is drawn.
     *
     * @param \App\Model\Entity\ArenaMatch $match The drawn match.
     * @return void
     */
    protected function startEliminationTiebreak(ArenaMatch $match): void
    {
        $rootMatchId = (int)($match->get('tiebreak_for_match_id') ?? $match->get('id'));
        $matches = $this->getTableLocator()->get('Matches');
        $tournament = $this->getTableLocator()->get('Tournaments')->get($match->get('tournament_id'));
        $rootMatch = $matches->get($rootMatchId);
        $completedTiebreaks = $matches->find()
            ->where(['tiebreak_for_match_id' => $rootMatchId])
            ->count();

        $playerIds = [
            (int)$rootMatch->get('white_player_id'),
            (int)$rootMatch->get('black_player_id'),
        ];
        if ($completedTiebreaks % 2 === 0) {
            $playerIds = [$playerIds[1], $playerIds[0]];
        }

        $this->createEliminationMatch(
            $tournament,
            (int)$match->get('round_number'),
            (int)$match->get('bracket_position'),
            $playerIds,
            true,
            $rootMatchId,
            false,
            (bool)$rootMatch->get('is_third_place'),
        );
    }

    /**
     * Advance a completed elimination round once every pairing is decided.
     *
     * @param \App\Model\Entity\ArenaMatch $match The newly completed match.
     * @return void
     */
    protected function advanceEliminationTournament(ArenaMatch $match): void
    {
        $tournaments = $this->getTableLocator()->get('Tournaments');
        $tournament = $tournaments->get($match->get('tournament_id'));
        if ($match->get('result') === 'Draw') {
            $this->startEliminationTiebreak($match);

            return;
        }

        $this->awardEliminationResult($match);
        $roundNumber = (int)$match->get('round_number');
        $progress = $this->roundProgress($tournament);
        if (
            !$progress['rounds'][$roundNumber]['complete']
            || $roundNumber >= (int)$tournament->get('total_rounds')
        ) {
            return;
        }

        $this->startEliminationRound($tournament, $roundNumber + 1, false);
    }

    /**
     * Award the decisive game result in a knockout pairing.
     *
     * @param \App\Model\Entity\ArenaMatch $match The decisive match.
     * @return void
     */
    protected function awardEliminationResult(ArenaMatch $match): void
    {
        $registrations = $this->getTableLocator()->get('TournamentRegistrations');
        $white = $registrations->find()
            ->where([
                'tournament_id' => $match->get('tournament_id'),
                'user_id' => $match->get('white_player_id'),
            ])
            ->first();
        $black = $registrations->find()
            ->where([
                'tournament_id' => $match->get('tournament_id'),
                'user_id' => $match->get('black_player_id'),
            ])
            ->first();
        if ($white === null || $black === null) {
            throw new RuntimeException('An elimination match player is not registered in the tournament.');
        }

        $this->ranking->awardElimination($white, $black, (string)$match->get('result'));
        $registrations->saveOrFail($white);
        $registrations->saveOrFail($black);
    }

    /**
     * Create the next Swiss round after all current-round games are saved.
     *
     * @param \App\Model\Entity\ArenaMatch $match The completed match.
     * @return void
     */
    protected function advanceSwissTournament(ArenaMatch $match): void
    {
        /** @var \App\Model\Table\TournamentsTable $tournaments */
        $tournaments = $this->getTableLocator()->get('Tournaments');
        $tournament = $tournaments->find()
            ->where(['Tournaments.id' => $match->get('tournament_id')])
            ->first();
        if ($tournament === null || $tournament->get('tournament_format') !== 'swiss') {
            return;
        }

        $progress = $this->roundProgress($tournament);
        if (
            $progress['current_round'] === 0
            || !$progress['rounds'][$progress['current_round']]['complete']
            || $progress['current_round'] >= $progress['total_rounds']
        ) {
            return;
        }

        $this->startSwissRound($tournament, $progress['current_round'] + 1, false);
    }

    /**
     * Advance a completed round-robin round or its seeded playoffs.
     *
     * @param \App\Model\Entity\ArenaMatch $match The newly completed game.
     * @return void
     */
    protected function advanceLeagueTournament(ArenaMatch $match): void
    {
        $tournaments = $this->getTableLocator()->get('Tournaments');
        $tournament = $tournaments->find()
            ->where(['Tournaments.id' => $match->get('tournament_id')])
            ->first();
        if ($tournament === null || $tournament->get('tournament_format') !== 'league_playoffs') {
            return;
        }

        $registrations = $this->getTableLocator()->get('TournamentRegistrations');
        $playerCount = $registrations->find()
            ->where(['tournament_id' => $tournament->get('id')])
            ->count();
        if ($playerCount < 2) {
            return;
        }

        $leagueRounds = $this->roundRobinSchedule->roundCount($playerCount);
        if ((int)$match->get('round_number') > $leagueRounds && $match->get('result') === 'Draw') {
            $this->startEliminationTiebreak($match);

            return;
        }

        if ((int)$match->get('round_number') <= $leagueRounds) {
            $this->awardPoints($match, (string)$match->get('result'));
        } else {
            $this->awardEliminationResult($match);
        }

        $progress = $this->roundProgress($tournament);
        $roundNumber = (int)$match->get('round_number');
        if (
            $progress['rounds'][$roundNumber]['complete']
            && $roundNumber < $progress['total_rounds']
        ) {
            $this->startLeagueRound($tournament, $roundNumber + 1, false);
        }
    }

    /**
     * The engine instance for the current position of a match.
     *
     * @param \App\Model\Entity\ArenaMatch $match The match.
     * @return \App\Service\Chess\ChessEngine
     */
    public function engine(ArenaMatch $match): ChessEngine
    {
        // The engine is always rebuilt from the opening position and the stored
        // moves, so the position never depends on a stale FEN.
        $engine = new ChessEngine(ChessEngine::START_FEN);
        foreach ($match->get('moves') as $move) {
            $engine->move((string)$move);
        }

        return $engine;
    }

    /**
     * Play a move.
     *
     * @param \App\Model\Entity\ArenaMatch $match The match.
     * @param \App\Model\Entity\User $user The player that moves.
     * @param string $from Origin square.
     * @param string $to Destination square.
     * @param string|null $promotion Promotion piece.
     * @param int $elapsedMillis Milliseconds the player spent on the move.
     * @return array{ok: bool, message: string, state: array<string, mixed>}
     */
    public function play(
        ArenaMatch $match,
        User $user,
        string $from,
        string $to,
        ?string $promotion = null,
        int $elapsedMillis = 0,
    ): array {
        if ($match->get('status') !== 'Live') {
            return $this->failed('This game is already finished.', $match);
        }

        $isWhite = (int)$match->get('white_player_id') === (int)$user->get('id');
        $isBlack = (int)$match->get('black_player_id') === (int)$user->get('id');
        if (!$isWhite && !$isBlack) {
            return $this->failed('You are not a player of this game.', $match);
        }

        $engine = $this->engine($match);
        $turn = $engine->turn();
        if (($turn === 'w' && !$isWhite) || ($turn === 'b' && !$isBlack)) {
            return $this->failed('It is not your turn.', $match);
        }

        $uci = strtolower($from . $to . ($promotion !== null ? strtolower($promotion) : ''));
        $applied = $engine->move($uci);
        if ($applied === null) {
            return $this->failed('That move is not legal in this position.', $match);
        }

        $remaining = $match->timeFor($turn) - max(0, $elapsedMillis);
        if ($remaining <= 0) {
            // The clock of the side to move expired before the move was sent.
            $match->setTimeFor($turn, 0);
            $this->finish($match, $engine, 'timeout', 0, $turn);
            $this->saveMatch($match);

            return [
                'ok' => true,
                'message' => 'Your clock ran out and the game is over.',
                'state' => $this->state($match),
            ];
        }

        $remaining += (int)$match->get('increment_ms');

        $match->setTimeFor($turn, $remaining);
        $match->set('moves', array_merge($match->get('moves'), [$uci]));
        $match->set('fen', $engine->toFen());

        $termination = $engine->terminationReason();
        if ($termination !== null) {
            $this->finish($match, $engine, $termination, $remaining, $turn);
        }

        $this->saveMatch($match);

        return [
            'ok' => true,
            'message' => 'Move played.',
            'state' => $this->state($match),
        ];
    }

    /**
     * Concede the game.
     *
     * @param \App\Model\Entity\ArenaMatch $match The match.
     * @param \App\Model\Entity\User $user The player that resigns.
     * @return array{ok: bool, message: string, state: array<string, mixed>}
     */
    public function resign(ArenaMatch $match, User $user): array
    {
        if ($match->get('status') !== 'Live') {
            return $this->failed('This game is already finished.', $match);
        }

        $isWhite = (int)$match->get('white_player_id') === (int)$user->get('id');
        $isBlack = (int)$match->get('black_player_id') === (int)$user->get('id');
        if (!$isWhite && !$isBlack) {
            return $this->failed('You are not a player of this game.', $match);
        }

        $engine = $this->engine($match);
        $result = $isWhite ? 'Black_Win' : 'White_Win';
        $turn = $engine->turn();
        $this->finish($match, $engine, 'resign', $match->timeFor($turn), $turn, $result);
        $this->saveMatch($match);

        return [
            'ok' => true,
            'message' => 'You resigned the game.',
            'state' => $this->state($match),
        ];
    }

    /**
     * Agree a draw with the opponent.
     *
     * @param \App\Model\Entity\ArenaMatch $match The match.
     * @param \App\Model\Entity\User $user The player that offers the draw.
     * @return array{ok: bool, message: string, state: array<string, mixed>}
     */
    public function draw(ArenaMatch $match, User $user): array
    {
        if ($match->get('status') !== 'Live') {
            return $this->failed('This game is already finished.', $match);
        }

        $engine = $this->engine($match);
        $turn = $engine->turn();
        $this->finish($match, $engine, 'draw_agreed', $match->timeFor($turn), $turn);
        $this->saveMatch($match);

        return [
            'ok' => true,
            'message' => 'The game ended in a draw.',
            'state' => $this->state($match),
        ];
    }

    /**
     * Force a result, used by the admin match simulation tools.
     *
     * @param \App\Model\Entity\ArenaMatch $match The match.
     * @param string $result `White_Win`, `Black_Win` or `Draw`.
     * @param string $termination Termination reason.
     * @return array{ok: bool, message: string, state: array<string, mixed>}
     */
    public function forceResult(ArenaMatch $match, string $result, string $termination = 'admin_decision'): array
    {
        $engine = $this->engine($match);
        $turn = $engine->turn();
        $this->finish($match, $engine, $termination, $match->timeFor($turn), $turn, $result);
        $this->saveMatch($match);

        return [
            'ok' => true,
            'message' => 'The result was recorded.',
            'state' => $this->state($match),
        ];
    }

    /**
     * Build a round-by-round tree of a contest for the bracket/standings view.
     *
     * For single elimination (and league playoffs' knockout stage) the tree
     * links each match to the two matches whose winners feed it, so the viewer
     * can follow the bracket from the first round to the final. For a
     * round-robin league the tree groups the games by round.
     *
     * @param \App\Model\Entity\Tournament $tournament The contest.
     * @return array<string, mixed>
     */
    public function roundTree(Tournament $tournament): array
    {
        /** @var \App\Model\Table\MatchesTable $matches */
        $matches = $this->getTableLocator()->get('Matches');
        $format = (string)$tournament->get('tournament_format');

        $rows = $matches->find()
            ->contain(['WhitePlayers', 'BlackPlayers'])
            ->where(['Matches.tournament_id' => $tournament->get('id')])
            ->orderBy(['Matches.round_number' => 'ASC', 'Matches.id' => 'ASC'])
            ->all()
            ->toList();

        $byes = $this->getTableLocator()->get('TournamentByes')->find()
            ->contain(['Users'])
            ->where(['TournamentByes.tournament_id' => $tournament->get('id')])
            ->orderBy(['TournamentByes.round_number' => 'ASC', 'TournamentByes.id' => 'ASC'])
            ->all()
            ->toList();

        $rounds = [];
        foreach ($rows as $match) {
            $roundNumber = (int)$match->get('round_number');
            if (!isset($rounds[$roundNumber])) {
                $rounds[$roundNumber] = [
                    'round' => $roundNumber,
                    'matches' => [],
                    'byes' => [],
                ];
            }
            $rounds[$roundNumber]['matches'][] = [
                'id' => (int)$match->get('id'),
                'round' => $roundNumber,
                'bracket_position' => (int)($match->get('bracket_position') ?? 0),
                'is_tiebreak' => (bool)$match->get('is_tiebreak'),
                'is_third_place' => (bool)$match->get('is_third_place'),
                'status' => (string)$match->get('status'),
                'result' => (string)($match->get('result') ?? ''),
                'white' => [
                    'id' => (int)$match->get('white_player_id'),
                    'username' => (string)($match->get('white_player')['username'] ?? 'TBD'),
                ],
                'black' => [
                    'id' => (int)$match->get('black_player_id'),
                    'username' => (string)($match->get('black_player')['username'] ?? 'TBD'),
                ],
            ];
        }
        // Attach byes to their rounds.
        foreach ($byes as $bye) {
            $roundNumber = (int)$bye->get('round_number');
            if (!isset($rounds[$roundNumber])) {
                $rounds[$roundNumber] = ['round' => $roundNumber, 'matches' => [], 'byes' => []];
            }
            $rounds[$roundNumber]['byes'][] = [
                'id' => (int)$bye->get('id'),
                'round' => $roundNumber,
                'user_id' => (int)$bye->get('user_id'),
                'username' => (string)($bye->get('user')['username'] ?? 'TBD'),
                'points_awarded' => (float)$bye->get('points_awarded'),
            ];
        }

        $rounds = [];
        foreach ($rows as $match) {
            $roundNumber = (int)$match->get('round_number');
            if (!isset($rounds[$roundNumber])) {
                $rounds[$roundNumber] = [
                    'round' => $roundNumber,
                    'matches' => [],
                ];
            }
            $rounds[$roundNumber]['matches'][] = [
                'id' => (int)$match->get('id'),
                'round' => $roundNumber,
                'bracket_position' => (int)($match->get('bracket_position') ?? 0),
                'is_tiebreak' => (bool)$match->get('is_tiebreak'),
                'is_third_place' => (bool)$match->get('is_third_place'),
                'status' => (string)$match->get('status'),
                'result' => (string)($match->get('result') ?? ''),
                'white' => [
                    'id' => (int)$match->get('white_player_id'),
                    'username' => (string)($match->get('white_player')['username'] ?? 'TBD'),
                ],
                'black' => [
                    'id' => (int)$match->get('black_player_id'),
                    'username' => (string)($match->get('black_player')['username'] ?? 'TBD'),
                ],
            ];
        }

        ksort($rounds);

        $isElimination = $format === 'elimination';
        $isLeague = $format === 'league_playoffs';

        // For elimination, link a match to the two previous-round winners that
        // feed it using bracket positions (position p in round R is fed by
        // positions 2p-1 and 2p in round R-1).
        if ($isElimination) {
            $byKey = [];
            foreach ($rows as $match) {
                $byKey[(int)$match->get('round_number') . ':' . (int)$match->get('bracket_position')] = $match;
            }
            foreach ($rounds as $roundNumber => $round) {
                if ($roundNumber === 1) {
                    continue;
                }
                foreach ($round['matches'] as $index => $node) {
                    if ($node['is_third_place']) {
                        // The third-place playoff is contested by the semifinal
                        // runners-up; it does not feed a later round.
                        $rounds[$roundNumber]['matches'][$index]['feeds'] = [];
                        continue;
                    }
                    $parentPosition = (int)$node['bracket_position'];
                    $parentA = $byKey[($roundNumber - 1) . ':' . ($parentPosition * 2 - 1)] ?? null;
                    $parentB = $byKey[($roundNumber - 1) . ':' . ($parentPosition * 2)] ?? null;
                    $rounds[$roundNumber]['matches'][$index]['feeds'] = [
                        $parentA === null ? null : (int)$parentA->get('id'),
                        $parentB === null ? null : (int)$parentB->get('id'),
                    ];
                }
            }
        }

        // For league playoffs, label the rounds: league rounds, then semifinals,
        // then the final round (championship final + third-place playoff).
        $leagueRounds = 0;
        if ($isLeague) {
            $playerCount = count($rows) > 0 ? $this->countPlayers($tournament) : 0;
            $leagueRounds = $playerCount % 2 === 0 ? $playerCount - 1 : $playerCount;
        }

        $roundLabels = [];
        foreach (array_keys($rounds) as $roundNumber) {
            $roundLabels[$roundNumber] = $this->roundLabel($tournament, $roundNumber, $leagueRounds);
        }

        return [
            'format' => $format,
            'is_elimination' => $isElimination,
            'is_league' => $isLeague,
            'league_rounds' => $leagueRounds,
            'total_rounds' => (int)$tournament->get('total_rounds'),
            'rounds' => array_values($rounds),
            'round_labels' => $roundLabels,
        ];
    }

    /**
     * Count the registered players of a contest.
     *
     * @param \App\Model\Entity\Tournament $tournament The contest.
     * @return int
     */
    protected function countPlayers(Tournament $tournament): int
    {
        /** @var \App\Model\Table\TournamentRegistrationsTable $registrations */
        $registrations = $this->getTableLocator()->get('TournamentRegistrations');

        return (int)$registrations
            ->find()
            ->where(['TournamentRegistrations.tournament_id' => $tournament->get('id')])
            ->count();
    }

    /**
     * A human label for a round.
     *
     * @param \App\Model\Entity\Tournament $tournament The contest.
     * @param int $roundNumber The round.
     * @param int $leagueRounds Number of league rounds (league format only).
     * @return string
     */
    protected function roundLabel(Tournament $tournament, int $roundNumber, int $leagueRounds): string
    {
        $format = (string)$tournament->get('tournament_format');
        if ($format === 'elimination') {
            $total = (int)$tournament->get('total_rounds');
            if ($total >= 4 && $roundNumber === $total - 1) {
                return 'Semifinals';
            }
            if ($roundNumber === $total) {
                return (int)$tournament->get('filled_slots') >= 4 ? 'Final + 3rd place' : 'Final';
            }

            return 'Round ' . $roundNumber;
        }
        if ($format === 'league_playoffs') {
            if ($roundNumber <= $leagueRounds) {
                return 'League round ' . $roundNumber;
            }
            if ($roundNumber === $leagueRounds + 1) {
                return 'Semifinals';
            }

            return 'Final + 3rd place';
        }

        return 'Round ' . $roundNumber;
    }

    /**
     * A JSON friendly snapshot of a match.
     *
     * @param \App\Model\Entity\ArenaMatch $match The match.
     * @return array<string, mixed>
     */
    public function state(ArenaMatch $match): array
    {
        $engine = $this->engine($match);
        $moves = [];
        foreach ($engine->history() as $move) {
            $moves[] = [
                'san' => $move['san'] ?? '',
                'from' => $move['from'],
                'to' => $move['to'],
                'piece' => $move['type'],
                'capture' => (bool)($move['capture'] ?? false),
                'castle' => $move['castle'] ?? null,
                'promotion' => $move['promotion'] ?? null,
            ];
        }

        return [
            'id' => (int)$match->get('id'),
            'fen' => $engine->toFen(),
            'turn' => $engine->turn(),
            'status' => $match->get('status'),
            'result' => $match->get('result'),
            'termination' => $match->get('termination'),
            'is_tiebreak' => (bool)$match->get('is_tiebreak'),
            'duration_seconds' => (int)($match->durationSeconds() ?? 0),
            'white_time_ms' => (int)$match->get('white_time_ms'),
            'black_time_ms' => (int)$match->get('black_time_ms'),
            'increment_ms' => (int)$match->get('increment_ms'),
            'white_player' => [
                'id' => (int)($match->get('white_player_id') ?? 0),
                'username' => (string)($match->get('white_player')['username'] ?? 'White'),
                'rating' => (int)($match->get('white_player')['rating'] ?? 0),
            ],
            'black_player' => [
                'id' => (int)($match->get('black_player_id') ?? 0),
                'username' => (string)($match->get('black_player')['username'] ?? 'Black'),
                'rating' => (int)($match->get('black_player')['rating'] ?? 0),
            ],
            'evaluation' => round($engine->evaluate(), 2),
            'in_check' => $engine->isCheck(),
            'game_over' => $match->get('status') === 'Completed' || $engine->isGameOver(),
            'moves' => $moves,
        ];
    }

    /**
     * The legal destinations of a square for the side to move.
     *
     * @param \App\Model\Entity\ArenaMatch $match The match.
     * @param string $square Origin square.
     * @return array<int, string>
     */
    public function legalTargets(ArenaMatch $match, string $square): array
    {
        return $this->engine($match)->legalTargets(strtolower($square));
    }

    /**
     * Finish a game, store the PGN and award the points.
     *
     * @param \App\Model\Entity\ArenaMatch $match The match.
     * @param \App\Service\Chess\ChessEngine $engine The engine.
     * @param string $termination Termination reason.
     * @param int $moverTimeMillis The remaining time of the side that moved.
     * @param string $moverTurn The side that moved.
     * @param string|null $forcedResult Force a specific result.
     * @return void
     */
    protected function finish(
        ArenaMatch $match,
        ChessEngine $engine,
        string $termination,
        int $moverTimeMillis,
        string $moverTurn,
        ?string $forcedResult = null,
    ): void {
        $result = $forcedResult ?? $this->resultFor($termination, $moverTurn, $moverTimeMillis);
        if ($result === null) {
            return;
        }

        $match->set('result', $result);
        $match->set('termination', $termination);
        $match->set('status', 'Completed');
        $match->set('ended_at', date('Y-m-d H:i:s'));
        $match->set('pgn', $engine->pgn($this->pgnHeaders($match)));
    }

    /**
     * The result of a finished game.
     *
     * @param string $termination Termination reason.
     * @param string $moverTurn The side that moved last.
     * @param int $moverTimeMillis The remaining time of the side that moved last.
     * @return string|null
     */
    protected function resultFor(string $termination, string $moverTurn, int $moverTimeMillis): ?string
    {
        return match ($termination) {
            'checkmate' => $moverTurn === 'w' ? 'Black_Win' : 'White_Win',
            'timeout' => $moverTimeMillis <= 0
                ? ($moverTurn === 'w' ? 'Black_Win' : 'White_Win')
                : ($moverTurn === 'w' ? 'White_Win' : 'Black_Win'),
            'resign' => $moverTurn === 'w' ? 'Black_Win' : 'White_Win',
            'stalemate', 'threefold_repetition', 'insufficient_material', 'fifty_move_rule', 'draw_agreed' => 'Draw',
            default => null,
        };
    }

    /**
     * Award the fantasy points of a finished game to both registrations.
     *
     * @param \App\Model\Entity\ArenaMatch $match The match.
     * @param string $result The result.
     * @return void
     */
    protected function awardPoints(ArenaMatch $match, string $result): void
    {
        /** @var \App\Model\Table\TournamentRegistrationsTable $registrations */
        $registrations = $this->getTableLocator()->get('TournamentRegistrations');

        $white = $registrations->find()
            ->where([
                'tournament_id' => $match->get('tournament_id'),
                'user_id' => $match->get('white_player_id'),
            ])
            ->first();
        $black = $registrations->find()
            ->where([
                'tournament_id' => $match->get('tournament_id'),
                'user_id' => $match->get('black_player_id'),
            ])
            ->first();

        if ($white === null || $black === null) {
            return;
        }

        /** @var \App\Model\Table\TournamentsTable $tournaments */
        $tournaments = $this->getTableLocator()->get('Tournaments');
        $tournament = $tournaments->find()
            ->where(['Tournaments.id' => $match->get('tournament_id')])
            ->first();
        if ($tournament === null) {
            return;
        }

        $baseMillis = (int)$tournament->get('base_seconds') * 1000;
        if (in_array($tournament->get('tournament_format'), ['swiss', 'league_playoffs'], true)) {
            $this->ranking->awardSwiss(
                $white,
                $black,
                $result,
                (int)$match->get('white_time_ms'),
                (int)$match->get('black_time_ms'),
                $baseMillis,
            );
        } else {
            $this->ranking->award(
                $white,
                $black,
                $result,
                (int)$match->get('white_time_ms'),
                (int)$match->get('black_time_ms'),
                $baseMillis,
            );
        }

        $registrations->saveOrFail($white);
        $registrations->saveOrFail($black);
    }

    /**
     * The starting clock of a match in milliseconds.
     *
     * @param \App\Model\Entity\ArenaMatch $match The match.
     * @return int
     */
    protected function baseClock(ArenaMatch $match): int
    {
        /** @var \App\Model\Table\TournamentsTable $tournaments */
        $tournaments = $this->getTableLocator()->get('Tournaments');
        $tournament = $tournaments->find()->where(['Tournaments.id' => $match->get('tournament_id')])->first();

        if ($tournament === null) {
            return 180000;
        }

        return (int)$tournament->get('base_seconds') * 1000;
    }

    /**
     * The PGN headers of a match.
     *
     * @param \App\Model\Entity\ArenaMatch $match The match.
     * @return array<string, string>
     */
    protected function pgnHeaders(ArenaMatch $match): array
    {
        $white = $this->playerName((int)$match->get('white_player_id'));
        $black = $this->playerName((int)$match->get('black_player_id'));

        return [
            'Event' => 'Chess Arena',
            'Site' => 'Chess Arena',
            'Date' => date('Y.m.d'),
            'Round' => (string)$match->get('round_number'),
            'White' => $white,
            'Black' => $black,
            'Result' => $this->resultNotation((string)$match->get('result')),
        ];
    }

    /**
     * The name of a player.
     *
     * @param int $userId The player.
     * @return string
     */
    protected function playerName(int $userId): string
    {
        /** @var \App\Model\Table\UsersTable $users */
        $users = $this->getTableLocator()->get('Users');
        $user = $users->find()->where(['Users.id' => $userId])->first();

        return $user === null ? 'Unknown' : (string)$user->get('username');
    }

    /**
     * The PGN notation of a result.
     *
     * @param string $result The result.
     * @return string
     */
    protected function resultNotation(string $result): string
    {
        return match ($result) {
            'White_Win' => '1-0',
            'Black_Win' => '0-1',
            'Draw' => '1/2-1/2',
            default => '*',
        };
    }

    /**
     * Persist the match.
     *
     * @param \App\Model\Entity\ArenaMatch $match The match.
     * @return void
     */
    protected function saveMatch(ArenaMatch $match): void
    {
        /** @var \App\Model\Table\MatchesTable $matches */
        $matches = $this->getTableLocator()->get('Matches');
        $connection = $matches->getConnection();
        $connection->transactional(function () use ($matches, $match): void {
            $alreadyCompleted = false;
            if ($match->get('id') !== null) {
                $storedStatus = $matches->find()
                    ->select(['status'])
                    ->where(['Matches.id' => $match->get('id')])
                    ->first();
                $alreadyCompleted = $storedStatus !== null && $storedStatus->get('status') === 'Completed';
            }

            $matches->saveOrFail($match);
            if ($match->get('status') !== 'Completed' || $alreadyCompleted) {
                return;
            }

            $tournament = $this->getTableLocator()->get('Tournaments')
                ->find()
                ->where(['Tournaments.id' => $match->get('tournament_id')])
                ->first();
            if ($tournament?->get('tournament_format') === 'swiss') {
                $this->awardPoints($match, (string)$match->get('result'));
                $this->advanceSwissTournament($match);
            } elseif ($tournament?->get('tournament_format') === 'elimination') {
                $this->advanceEliminationTournament($match);
            } elseif ($tournament?->get('tournament_format') === 'league_playoffs') {
                $this->advanceLeagueTournament($match);
            } else {
                $this->awardPoints($match, (string)$match->get('result'));
            }
        });
    }

    /**
     * Build a failed result with the current state of the match.
     *
     * @param string $message The reason.
     * @param \App\Model\Entity\ArenaMatch $match The match.
     * @return array{ok: bool, message: string, state: array<string, mixed>}
     */
    protected function failed(string $message, ArenaMatch $match): array
    {
        return [
            'ok' => false,
            'message' => $message,
            'state' => $this->state($match),
        ];
    }
}
