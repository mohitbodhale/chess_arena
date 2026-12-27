<?php
declare(strict_types=1);

namespace App\Controller;

use App\Model\Table\MatchesTable;
use App\Model\Table\TournamentsTable;
use App\Rbac\Permission;
use App\Rbac\RoleRegistry;
use App\Service\Tournament\MatchService;
use App\Service\Tournament\PayoutService;
use App\Service\Tournament\TournamentService;
use Cake\Event\EventInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * The workspace of an organizer.
 *
 * An organizer runs their own contests. Every action is scoped to the
 * contests they own and the policies reject anything else.
 */
class OrganizerController extends AppController
{
    public function beforeFilter(EventInterface $event): ?ResponseInterface
    {
        $user = $this->currentUser();
        if ($user === null) {
            return $this->redirect($this->homeRouteFor(null));
        }
        $role = $user->getRoleName();
        if ($role !== RoleRegistry::ADMIN && $role !== RoleRegistry::ORGANIZER) {
            $this->Flash->error('Access denied.');
            return $this->redirect($this->homeRouteFor($user));
        }
        return null;
    }

    /**
     * @var \App\Model\Table\TournamentsTable
     */
    protected $Tournaments;

    /**
     * @var \App\Model\Table\MatchesTable
     */
    protected $Matches;

    /**
     * @var \App\Service\Tournament\TournamentService
     */
    protected $tournamentService;

    /**
     * @var \App\Service\Tournament\PayoutService
     */
    protected $payoutService;

    /**
     * @var \App\Service\Tournament\MatchService
     */
    protected $matchService;

    /**
     * Initialize method.
     *
     * @return void
     */
    public function initialize(): void
    {
        parent::initialize();

        $this->Tournaments = $this->getTableLocator()->get('Tournaments');
        $this->Matches = $this->getTableLocator()->get('Matches');
        $this->tournamentService = new TournamentService();
        $this->payoutService = new PayoutService();
        $this->matchService = new MatchService();
    }

    /**
     * The overview of the contests the organizer runs.
     *
     * @return void
     */
    public function dashboard(): void
    {
        $userId = $this->currentUserId();

        $contests = $this->Tournaments->find()
            ->where(['Tournaments.organizer_id' => $userId])
            ->orderBy(['Tournaments.id' => 'DESC'])
            ->all()
            ->toList();

        $liveCount = 0;
        $seats = 0;
        $pool = 0.0;
        foreach ($contests as $contest) {
            if ($contest->get('status') === 'Live') {
                $liveCount++;
            }
            $seats += (int)$contest->get('filled_slots');
            $pool += (float)$contest->get('prize_pool');
        }

        $matches = $this->Matches->find()
            ->where(['Matches.tournament_id IN' => array_map(
                fn ($contest) => $contest->get('id'),
                $contests,
            ) ?: [0]])
            ->contain(['Tournaments', 'WhitePlayers', 'BlackPlayers'])
            ->orderBy(['Matches.id' => 'DESC'])
            ->limit(10)
            ->all()
            ->toList();

        $this->set([
            'contests' => $contests,
            'liveCount' => $liveCount,
            'seats' => $seats,
            'pool' => round($pool, 2),
            'matches' => $matches,
            'currentUser' => $this->currentUser(),
            'currentRole' => $this->currentUser()?->getRoleName(),
        ]);
    }

    /**
     * The contests of the organizer.
     *
     * @return void
     */
    public function tournaments(): void
    {
        $query = $this->Tournaments->find()
            ->where(['Tournaments.organizer_id' => $this->currentUserId()])
            ->orderBy(['Tournaments.id' => 'DESC']);

        $contests = $this->paginate($query, ['limit' => 15]);

        $this->set([
            'contests' => $contests,
            'currentUser' => $this->currentUser(),
            'currentRole' => $this->currentUser()?->getRoleName(),
        ]);
    }

    /**
     * The tournament creator.
     *
     * @return \Cake\Http\Response|null
     */
    public function addTournament()
    {
        $tournament = $this->Tournaments->newEmptyEntity();

        if ($this->request->is('post')) {
            $data = $this->request->getData();
            // The platform fee belongs to the administration.
            unset($data['platform_fee']);
            $data['prize_breakdown'] = $this->payoutService->podiumBreakdown(
                (int)($data['max_slots'] ?? 64),
            );

            try {
                $tournament = $this->tournamentService->create($data, $this->currentUserId());
                $this->Flash->success(sprintf('The contest "%s" is live for entries.', $tournament->get('title')));

                return $this->redirect(['action' => 'slots', $tournament->get('id')]);
            } catch (RuntimeException $exception) {
                $this->Flash->error($exception->getMessage());
            }
        }

        $this->set([
            'tournament' => $tournament,
            'templates' => $this->payoutService->templates(),
            'currentUser' => $this->currentUser(),
            'currentRole' => $this->currentUser()?->getRoleName(),
        ]);
    }

    /**
     * Edit a contest of the organizer.
     *
     * @param string|null $id The contest.
     * @return \Cake\Http\Response|null
     */
    public function editTournament(?string $id = null)
    {
        $tournament = $this->Tournaments->get($id);
        $this->Authorization->authorize($tournament, 'update');

        if ($this->request->is('post')) {
            $data = $this->request->getData();
            unset($data['tournament_format'], $data['total_rounds']);
            // The platform fee belongs to the administration.
            unset($data['platform_fee']);
            $maxSlots = (int)($data['max_slots'] ?? $tournament->get('max_slots'));
            $data['prize_breakdown'] = $this->payoutService->podiumBreakdown($maxSlots);
            $data['prize_winners_count'] = min(3, max(1, $maxSlots));
            $tournament = $this->Tournaments->patchEntity($tournament, $data);
            if ($this->Tournaments->save($tournament)) {
                $this->Flash->success('The contest was updated.');

                return $this->redirect(['action' => 'tournaments']);
            }
            $this->Flash->error('The contest could not be updated.');
        }

        $this->set([
            'tournament' => $tournament,
            'templates' => $this->payoutService->templates(),
            'currentUser' => $this->currentUser(),
            'currentRole' => $this->currentUser()?->getRoleName(),
        ]);
    }

    /**
     * The slot manager of a contest.
     *
     * @param string|null $id The contest.
     * @return void
     */
    public function slots(?string $id = null): void
    {
        $tournament = $this->Tournaments->get($id);
        $this->Authorization->authorize($tournament, 'manage');

        $registrations = $this->tournamentService->registrations((int)$tournament->get('id'));
        $matches = $this->Matches->find()
            ->where(['Matches.tournament_id' => $tournament->get('id')])
            ->orderBy(['Matches.round_number' => 'ASC', 'Matches.id' => 'ASC'])
            ->contain(['WhitePlayers', 'BlackPlayers'])
            ->all()
            ->toList();
        $roundByes = $this->getTableLocator()->get('TournamentByes')->find()
            ->where(['TournamentByes.tournament_id' => $tournament->get('id')])
            ->contain(['Users'])
            ->orderBy(['TournamentByes.round_number' => 'ASC'])
            ->all()
            ->toList();

        $this->set([
            'tournament' => $tournament,
            'registrations' => $registrations,
            'matches' => $matches,
            'roundProgress' => $this->matchService->roundProgress($tournament),
            'roundByes' => $roundByes,
            'prizeRows' => $this->payoutService->rows($tournament),
            'currentUser' => $this->currentUser(),
            'currentRole' => $this->currentUser()?->getRoleName(),
        ]);
    }

    /**
     * Start a contest and pair the players.
     *
     * @param string|null $id The contest.
     * @return \Cake\Http\Response|null
     */
    public function start(?string $id = null)
    {
        $this->request->allowMethod(['post']);

        $tournament = $this->Tournaments->get($id);
        $this->Authorization->authorize($tournament, 'manage');

        try {
            $created = $this->matchService->start($tournament);
            if ($created === 0) {
                $this->Flash->error('Register at least two players before starting this contest.');
            } else {
                $matchLabel = $created === 1 ? 'match' : 'matches';
                $this->Flash->success(sprintf(
                    '%d %s created for round 1 of %s.',
                    $created,
                    $matchLabel,
                    $tournament->get('title'),
                ));
            }
        } catch (RuntimeException $exception) {
            $this->Flash->error($exception->getMessage());
        }

        return $this->redirect(['action' => 'slots', $tournament->get('id')]);
    }

    /**
     * Settle a contest.
     *
     * @param string|null $id The contest.
     * @return \Cake\Http\Response|null
     */
    public function settle(?string $id = null)
    {
        $this->request->allowMethod(['post']);

        $tournament = $this->Tournaments->get($id);
        $this->Authorization->authorize($tournament, 'manage');

        try {
            $result = $this->tournamentService->settle($tournament, $this->currentUserId());
            $this->Flash->success(sprintf(
                'The contest was settled. ₹%s was paid out and ₹%s went to the platform.',
                number_format(array_sum($result['payouts']), 2),
                number_format($result['platform_revenue'], 2),
            ));
        } catch (RuntimeException $exception) {
            $this->Flash->error($exception->getMessage());
        }

        return $this->redirect(['action' => 'slots', $tournament->get('id')]);
    }

    /**
     * Remove a player from a contest.
     *
     * @param string|null $id The contest.
     * @param string|null $userId The player.
     * @return \Cake\Http\Response|null
     */
    public function removePlayer(?string $id = null, ?string $userId = null)
    {
        $this->request->allowMethod(['post']);

        $tournament = $this->Tournaments->get($id);
        $this->Authorization->authorize($tournament, 'manage');

        $result = $this->tournamentService->removePlayer(
            $tournament,
            (int)$userId,
            $this->currentUserId(),
        );

        if ($result['ok']) {
            $this->Flash->success($result['message']);
        } else {
            $this->Flash->error($result['message']);
        }

        return $this->redirect(['action' => 'slots', $tournament->get('id')]);
    }
}
