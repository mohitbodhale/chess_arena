<?php
declare(strict_types=1);

namespace App\Controller;

use App\Model\Table\MatchesTable;
use App\Model\Table\TournamentsTable;
use App\Model\Table\UsersTable;
use App\Model\Table\WalletTransactionsTable;
use App\Rbac\RoleRegistry;
use App\Service\Tournament\MatchService;
use App\Service\Tournament\PayoutService;
use App\Service\Tournament\SimulationService;
use App\Service\Tournament\TimeControl;
use App\Service\Tournament\TournamentService;
use App\Service\Tournament\WalletService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UploadedFileInterface;
use Cake\Event\EventInterface;
use RuntimeException;

/**
 * The control room of the arena.
 *
 * Every action is guarded by the role based access control layer, so only an
 * admin reaches this controller.
 */
class AdminController extends AppController
{
    public function beforeFilter(EventInterface $event): ?ResponseInterface
    {
        $user = $this->currentUser();
        if ($user === null || $user->getRoleName() !== RoleRegistry::ADMIN) {
            $this->Flash->error('Access denied: admin only.');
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
     * @var \App\Model\Table\UsersTable
     */
    protected $Users;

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
        $this->Users = $this->getTableLocator()->get('Users');
        $this->tournamentService = new TournamentService();
        $this->payoutService = new PayoutService();
        $this->matchService = new MatchService();
    }

    /**
     * The dashboard with the key figures of the arena.
     *
     * @return void
     */
    public function dashboard(): void
    {
        $registrations = $this->getTableLocator()->get('TournamentRegistrations');
        $wallet = new WalletService();

        $playerCount = $this->Users->find()->count();
        $contestCount = $this->Tournaments->find()->count();
        $liveMatches = $this->Matches->find('live')->count();

        $poolQuery = $this->Tournaments->find();
        $poolQuery->select(['total' => $poolQuery->func()->sum('prize_pool')]);
        $prizePool = round((float)($poolQuery->first()?->get('total') ?? 0), 2);

        $feeQuery = $this->getTableLocator()->get('WalletTransactions')->find();
        $feeQuery->select(['total' => $feeQuery->func()->sum('amount')]);
        $feeQuery->where(['WalletTransactions.type' => 'entry_fee']);
        $collected = round((float)($feeQuery->first()?->get('total') ?? 0), 2);

        $revenueQuery = $this->getTableLocator()->get('WalletTransactions')->find();
        $revenueQuery->select(['total' => $revenueQuery->func()->sum('amount')]);
        $revenueQuery->where(['WalletTransactions.type' => 'platform_commission']);
        $platformRevenue = round((float)($revenueQuery->first()?->get('total') ?? 0), 2);

        // The commission every contest owes, settled or still running.
        $projectedRevenue = 0.0;
        $commissionRows = [];
        foreach ($this->Tournaments->find()->all() as $contest) {
            $cut = $this->payoutService->platformCut($contest);
            $projectedRevenue += $cut;
            $commissionRows[] = [
                'contest' => $contest,
                'fee' => (float)$contest->get('platform_fee'),
                'collected' => $this->payoutService->collected($contest),
                'cut' => $cut,
                'pool' => $this->payoutService->distributablePool($contest),
            ];
        }
        $projectedRevenue = round($projectedRevenue, 2);
        usort($commissionRows, function (array $a, array $b): int {
            return $b['cut'] <=> $a['cut'];
        });



        $ledger = $wallet->auditLedger(12);

        $categoryChart = ['labels' => [], 'data' => []];
        foreach (TimeControl::CATEGORIES as $key => $meta) {
            $categoryChart['labels'][] = $meta['label'];
            $categoryChart['data'][] = $this->Tournaments->find()
                ->where(['Tournaments.category' => $key])
                ->count();
        }

        $statusChart = ['labels' => [], 'data' => []];
        foreach (['Upcoming', 'Live', 'Completed'] as $status) {
            $statusChart['labels'][] = $status;
            $statusChart['data'][] = $this->Tournaments->find()
                ->where(['Tournaments.status' => $status])
                ->count();
        }

        $recentContests = $this->Tournaments->find()
            ->contain(['Organizer'])
            ->orderBy(['Tournaments.id' => 'DESC'])
            ->limit(6)
            ->all()
            ->toList();

        $liveGames = $this->Matches->find('live')
            ->contain(['Tournaments', 'WhitePlayers', 'BlackPlayers'])
            ->orderBy(['Matches.id' => 'DESC'])
            ->limit(8)
            ->all()
            ->toList();

        $recentResults = $this->Matches->find()
            ->where(['Matches.status' => 'Completed'])
            ->contain(['Tournaments', 'WhitePlayers', 'BlackPlayers'])
            ->orderBy(['Matches.id' => 'DESC'])
            ->limit(8)
            ->all()
            ->toList();

        $this->set([
            'playerCount' => $playerCount,
            'contestCount' => $contestCount,
            'liveMatches' => $liveMatches,
            'prizePool' => $prizePool,
            'collected' => $collected,
            'platformRevenue' => $platformRevenue,
            'projectedRevenue' => $projectedRevenue,
            'commissionRows' => $commissionRows,
            'registrationCount' => $registrations->find()->count(),
            'categoryChart' => $categoryChart,
            'statusChart' => $statusChart,
            'ledger' => $ledger,
            'recentContests' => $recentContests,
            'liveGames' => $liveGames,
            'recentResults' => $recentResults,
            'currentUser' => $this->currentUser(),
            'currentRole' => $this->currentUser()?->getRoleName(),
        ]);
    }

    /**
     * Every contest of the arena.
     *
     * @return void
     */
    public function tournaments(): void
    {
        $query = $this->Tournaments->find()->contain(['Organizer']);

        $category = (string)($this->request->getQuery('category') ?? '');
        $status = (string)($this->request->getQuery('status') ?? '');
        if ($category !== '') {
            $query->where(['Tournaments.category' => $category]);
        }
        if ($status !== '') {
            $query->where(['Tournaments.status' => $status]);
        }

        $query->orderBy(['Tournaments.id' => 'DESC']);

        $contests = $this->paginate($query, ['limit' => 15]);

        $this->set([
            'contests' => $contests,
            'category' => $category,
            'status' => $status,
            'categories' => TimeControl::categories(),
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
            $organizerId = (int)($data['organizer_id'] ?? 0);
            if ($organizerId <= 0) {
                $organizerId = (int)$this->currentUserId();
            }
            $data['organizer_id'] = $organizerId;

            try {
                $tournament = $this->tournamentService->create($data, (int)$data['organizer_id']);
                $this->Flash->success(sprintf('The contest "%s" is live for entries.', $tournament->get('title')));

            return $this->redirect(['action' => 'slots', $tournament->get('id')]);
            } catch (RuntimeException $exception) {
                $this->Flash->error($exception->getMessage());
            }
        }

        $this->set([
            'tournament' => $tournament,
            'organizers' => $this->Users->find()->where(['Users.role_id IN' => [1, 2]])->all(),
            'currentUser' => $this->currentUser(),
            'currentRole' => $this->currentUser()?->getRoleName(),
        ]);
    }

    /**
     * Edit the configuration of a contest.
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
            $maxSlots = (int)($data['max_slots'] ?? $tournament->get('max_slots'));
            $data['prize_breakdown'] = $this->payoutService->podiumBreakdown($maxSlots);
            $data['prize_winners_count'] = min(3, max(1, $maxSlots));
            $tournament = $this->Tournaments->patchEntity($tournament, $data);
            if ($this->Tournaments->save($tournament)) {
                $this->Flash->success('The contest was updated.');

                return $this->redirect(['action' => 'tournaments']);
            }
            $this->Flash->error('The contest could not be updated. Please check the form errors.');
        }

        $this->set([
            'tournament' => $tournament,
            'organizers' => $this->Users->find()->where(['Users.role_id IN' => [1, 2]])->all(),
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
        $tournament = $this->Tournaments->get($id, ['contain' => ['Organizer']]);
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
     * Settle a contest and pay the prize money.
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
                'The contest was settled. ₹%s was paid out, ₹%s is still unclaimed and ₹%s is platform revenue.',
                number_format(array_sum($result['payouts']), 2),
                number_format($result['unclaimed'], 2),
                number_format($result['platform_revenue'], 2),
            ));
        } catch (RuntimeException $exception) {
            $this->Flash->error($exception->getMessage());
        }

        return $this->redirect(['action' => 'slots', $tournament->get('id')]);
    }

    /**
     * The wallet auditor.
     *
     * @return void
     */
    public function wallet(): void
    {
        $wallet = new WalletService();
        $query = $this->getTableLocator()->get('WalletTransactions')->find('ledger')
            ->contain(['Users', 'Tournaments']);

        $userId = $this->request->getQuery('user_id');
        if ($userId !== null && $userId !== '') {
            $query->where(['WalletTransactions.user_id' => (int)$userId]);
        }
        $type = (string)($this->request->getQuery('type') ?? '');
        if ($type !== '') {
            $query->where(['WalletTransactions.type' => $type]);
        }

        $entries = $this->paginate($query, ['limit' => 25]);

        $this->set([
            'entries' => $entries,
            'players' => $this->Users->find()->orderBy(['Users.username' => 'ASC'])->all(),
            'types' => WalletTransactionsTable::TYPES,
            'pendingDepositCount' => $this->getTableLocator()->get('DepositRequests')
                ->find()
                ->where(['DepositRequests.status' => 'pending'])
                ->count(),
            'pendingWithdrawalCount' => $this->getTableLocator()->get('WithdrawalRequests')
                ->find()
                ->where(['WithdrawalRequests.status' => 'pending'])
                ->count(),
            'currentUser' => $this->currentUser(),
            'currentRole' => $this->currentUser()?->getRoleName(),
        ]);
    }

    /**
     * Configure the payment QR shown to players.
     *
     * @return \Cake\Http\Response|null
     */
    public function paymentSettings()
    {
        $this->request->allowMethod(['get', 'post']);

        $settingsTable = $this->getTableLocator()->get('PaymentSettings');
        $settings = $settingsTable->find()->where(['id' => 1])->first();

        if ($this->request->is('post')) {
            $upload = $this->request->getData('qr_image');
            if (!$upload instanceof UploadedFileInterface || $upload->getError() !== UPLOAD_ERR_OK) {
                $this->Flash->error('Choose a payment QR image to upload.');

                return $this->redirect(['action' => 'paymentSettings']);
            }

            $size = $upload->getSize();
            if ($size === null || $size < 1 || $size > 5 * 1024 * 1024) {
                $this->Flash->error('The QR image must be larger than 0 bytes and no larger than 5 MB.');

                return $this->redirect(['action' => 'paymentSettings']);
            }

            $temporaryPath = $upload->getStream()->getMetadata('uri');
            if (!is_string($temporaryPath) || !is_file($temporaryPath)) {
                $this->Flash->error('The uploaded QR image could not be read.');

                return $this->redirect(['action' => 'paymentSettings']);
            }

            $imageInfo = getimagesize($temporaryPath);
            $extensions = [
                'image/png' => 'png',
                'image/jpeg' => 'jpg',
                'image/webp' => 'webp',
            ];
            $mimeType = is_array($imageInfo) ? ($imageInfo['mime'] ?? '') : '';
            if (!isset($extensions[$mimeType])) {
                $this->Flash->error('Upload a valid PNG, JPEG, or WebP QR image.');

                return $this->redirect(['action' => 'paymentSettings']);
            }

            $directory = WWW_ROOT . 'uploads' . DIRECTORY_SEPARATOR . 'payment-qr';
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                $this->Flash->error('The QR upload folder could not be created. Check the webroot folder permissions.');

                return $this->redirect(['action' => 'paymentSettings']);
            }

            $fileName = bin2hex(random_bytes(16)) . '.' . $extensions[$mimeType];
            $upload->moveTo($directory . DIRECTORY_SEPARATOR . $fileName);
            $relativePath = 'uploads/payment-qr/' . $fileName;

            if ($settings === null) {
                $settings = $settingsTable->newEmptyEntity();
                $settings->set('id', 1);
            }
            $settings->set('qr_image_path', $relativePath);

            if (!$settingsTable->save($settings)) {
                $this->Flash->error('The payment QR setting could not be saved.');

                return $this->redirect(['action' => 'paymentSettings']);
            }

            $this->Flash->success('The payment QR has been updated.');

            return $this->redirect(['action' => 'paymentSettings']);
        }

        $this->set([
            'qrImagePath' => $settings?->get('qr_image_path'),
            'currentUser' => $this->currentUser(),
            'currentRole' => $this->currentUser()?->getRoleName(),
        ]);
    }

    /**
     * Configure the signup bonus for new players.
     *
     * @return void
     */
    public function signupSettings(): void
    {
        $settings = $this->getTableLocator()->get('PaymentSettings')->get(1);

        $this->set([
            'signupBonusEnabled' => (bool)$settings->get('signup_bonus_enabled'),
            'currentUser' => $this->currentUser(),
            'currentRole' => $this->currentUser()?->getRoleName(),
        ]);
    }

    /**
     * Enable or disable the wallet bonus for newly registered players.
     *
     * @return \Cake\Http\Response|null
     */
    public function saveSignupBonusSetting()
    {
        $this->request->allowMethod(['post']);

        $settingsTable = $this->getTableLocator()->get('PaymentSettings');
        $settings = $settingsTable->get(1);
        $settings->set('signup_bonus_enabled', $this->request->getData('signup_bonus_enabled') === '1');

        if (!$settingsTable->save($settings)) {
            $this->Flash->error('The signup bonus setting could not be saved.');

            return $this->redirect(['action' => 'signupSettings']);
        }

        $this->Flash->success(
            $settings->get('signup_bonus_enabled')
                ? 'The ₹1,000 signup bonus is enabled for new accounts.'
                : 'The signup bonus is disabled for new accounts.',
        );

        return $this->redirect(['action' => 'signupSettings']);
    }

    /**
     * List deposit requests awaiting admin approval.
     *
     * @return void
     */
    public function depositRequests(): void
    {
        $query = $this->getTableLocator()->get('DepositRequests')
            ->find()
            ->contain(['Users'])
            ->order(['DepositRequests.status' => 'ASC', 'DepositRequests.created_at' => 'DESC']);

        $status = (string)($this->request->getQuery('status') ?? 'pending');
        if ($status !== '') {
            $query->where(['DepositRequests.status' => $status]);
        }

        $requests = $this->paginate($query, ['limit' => 25]);

        $this->set([
            'requests' => $requests,
            'status' => $status,
            'currentUser' => $this->currentUser(),
            'currentRole' => $this->currentUser()?->getRoleName(),
        ]);
    }

    /**
     * Approve or reject a deposit request and credit the player wallet.
     *
     * @return \Cake\Http\Response|null
     */
    public function approveDeposit()
    {
        $this->request->allowMethod(['post']);

        $requestId = (int)$this->request->getData('request_id');
        $action = (string)$this->request->getData('action');

        $requests = $this->getTableLocator()->get('DepositRequests');
        $depositRequest = $requests->get($requestId, ['contain' => ['Users']]);

        if (!$depositRequest->isPending()) {
            $this->Flash->error('This deposit request was already processed.');

            return $this->redirect(['action' => 'depositRequests']);
        }

        if ($action === 'approve') {
            if (trim((string)$depositRequest->get('utr_number')) === '') {
                $this->Flash->error('This request cannot be approved until the player submits a payment reference.');

                return $this->redirect(['action' => 'depositRequests']);
            }

            $wallet = new WalletService();
            $user = $depositRequest->get('user');

            if ($wallet->credit(
                $user,
                (float)$depositRequest->get('amount'),
                'deposit',
                sprintf('Deposit request #%d approved', $requestId),
                null,
                $this->currentUserId(),
                false,
            )) {
                $users = $this->getTableLocator()->get('Users');
                $users->save($user);

                $depositRequest->set([
                    'status' => 'approved',
                    'approved_by' => $this->currentUserId(),
                    'approved_at' => date('Y-m-d H:i:s'),
                ]);
                $requests->save($depositRequest);

                $this->Flash->success(sprintf(
                    '₹%s credited to %s.',
                    number_format((float)$depositRequest->get('amount'), 2),
                    $user->get('username'),
                ));
            } else {
                $this->Flash->error('The deposit could not be credited.');
            }
        } elseif ($action === 'reject') {
            $depositRequest->set('status', 'rejected');
            $requests->save($depositRequest);

            $this->Flash->success('Deposit request rejected.');
        }

        return $this->redirect(['action' => 'depositRequests']);
    }

    /**
     * List player withdrawal requests for manual admin review.
     *
     * @return void
     */
    public function withdrawalRequests(): void
    {
        $query = $this->getTableLocator()->get('WithdrawalRequests')
            ->find()
            ->contain(['Users'])
            ->orderBy(['WithdrawalRequests.status' => 'ASC', 'WithdrawalRequests.created_at' => 'DESC']);

        $status = (string)($this->request->getQuery('status') ?? 'pending');
        if (!in_array($status, ['pending', 'paid', 'rejected', ''], true)) {
            $status = 'pending';
        }
        if ($status !== '') {
            $query->where(['WithdrawalRequests.status' => $status]);
        }

        $this->set([
            'requests' => $this->paginate($query, ['limit' => 25]),
            'status' => $status,
            'currentUser' => $this->currentUser(),
            'currentRole' => $this->currentUser()?->getRoleName(),
        ]);
    }

    /**
     * Mark a manual payout as paid or reject it and return its reserved funds.
     *
     * @return \Cake\Http\Response|null
     */
    public function processWithdrawal()
    {
        $this->request->allowMethod(['post']);

        $requestId = (int)$this->request->getData('request_id');
        $action = (string)$this->request->getData('action');
        if (!in_array($action, ['paid', 'reject'], true)) {
            $this->Flash->error('Choose a valid withdrawal action.');

            return $this->redirect(['action' => 'withdrawalRequests']);
        }
        $payoutReference = trim((string)$this->request->getData('payout_reference'));
        if ($action === 'paid' && mb_strlen($payoutReference) > 100) {
            $this->Flash->error('The payout reference must be no longer than 100 characters.');

            return $this->redirect(['action' => 'withdrawalRequests']);
        }

        $withdrawals = $this->getTableLocator()->get('WithdrawalRequests');
        $users = $this->getTableLocator()->get('Users');
        $wallet = new WalletService();
        $connection = $withdrawals->getConnection();
        $processed = $connection->transactional(function () use (
            $withdrawals,
            $users,
            $wallet,
            $requestId,
            $action,
            $payoutReference,
        ): bool {
            $withdrawal = $withdrawals->find()
                ->where([
                    'WithdrawalRequests.id' => $requestId,
                    'WithdrawalRequests.status' => 'pending',
                ])
                ->epilog('FOR UPDATE')
                ->first();
            if ($withdrawal === null) {
                return false;
            }

            $withdrawal->set([
                'status' => $action === 'paid' ? 'paid' : 'rejected',
                'payout_reference' => $action === 'paid'
                    ? ($payoutReference ?: null)
                    : null,
                'processed_by' => $this->currentUserId(),
                'processed_at' => date('Y-m-d H:i:s'),
            ]);
            if (!$withdrawals->save($withdrawal)) {
                return false;
            }

            if ($action === 'paid') {
                return true;
            }

            $user = $users->find()
                ->where(['Users.id' => $withdrawal->get('user_id')])
                ->epilog('FOR UPDATE')
                ->first();
            if ($user === null) {
                return false;
            }

            if (!$wallet->refundWithdrawal(
                $user,
                (float)$withdrawal->get('deposit_amount'),
                (float)$withdrawal->get('winnings_amount'),
                $requestId,
                (int)$this->currentUserId(),
            )) {
                return false;
            }

            return $users->save($user) !== false;
        });

        if (!$processed) {
            $this->Flash->error('The withdrawal request was already processed or could not be updated.');

            return $this->redirect(['action' => 'withdrawalRequests']);
        }

        $this->Flash->success(
            $action === 'paid'
                ? 'Withdrawal marked as paid. The wallet funds remain withdrawn.'
                : 'Withdrawal rejected. The reserved funds were returned to the player.',
        );

        return $this->redirect(['action' => 'withdrawalRequests']);
    }

    /**
     * Credit or debit the wallet of a player.
     *
     * @return \Cake\Http\Response|null
     */
    public function adjustWallet()
    {
        $this->request->allowMethod(['post']);

        $users = $this->getTableLocator()->get('Users');
        $user = $users->get($this->request->getData('user_id'));
        $this->Authorization->authorize($user, 'adjustWallet');

        $amount = round((float)$this->request->getData('amount'), 2);
        $description = (string)$this->request->getData('description') ?? 'Manual adjustment';
        $toWinnings = (bool)$this->request->getData('to_winnings');

        if ($amount === 0.0) {
            $this->Flash->error('The amount must not be zero.');
            return $this->redirect(['action' => 'wallet']);
        }

        $wallet = new WalletService();
        if ($wallet->adjust($user, $amount, $description, $this->currentUserId(), $toWinnings)) {
            $users->save($user);
            $this->Flash->success(sprintf(
                '%s was applied to the wallet of %s.',
                $amount > 0 ? '₹' . number_format($amount, 2) : '-₹' . number_format(abs($amount), 2),
                $user->get('username'),
            ));
        } else {
            $this->Flash->error('The wallet holds not enough balance for this debit.');
        }

        return $this->redirect(['action' => 'wallet']);
    }

    /**
     * The match simulation tool.
     *
     * @param string|null $id The match.
     * @return void
     */
    public function simulate(?string $id = null): void
    {
        $query = $this->Matches->find()
            ->contain(['Tournaments', 'WhitePlayers', 'BlackPlayers'])
            ->orderBy(['Matches.id' => 'DESC']);

        $match = null;
        if ($id !== null) {
            $match = $this->Matches->get($id, [
                'contain' => ['Tournaments', 'WhitePlayers', 'BlackPlayers'],
            ]);
            $this->Authorization->authorize($match, 'simulate');
        }

        $this->set([
            'matches' => $query->limit(25)->all(),
            'match' => $match,
            'currentUser' => $this->currentUser(),
            'currentRole' => $this->currentUser()?->getRoleName(),
        ]);
    }

    /**
     * Run a simulation on a match.
     *
     * @param string|null $id The match.
     * @return \Cake\Http\Response|null
     */
    public function runSimulation(?string $id = null)
    {
        $this->request->allowMethod(['post']);

        $match = $this->Matches->get($id, ['contain' => ['Tournaments']]);
        $this->Authorization->authorize($match, 'simulate');

        $simulation = new SimulationService();
        $forced = $this->request->getData('result');
        $result = $simulation->simulate(
            $match,
            is_string($forced) && $forced !== '' ? $forced : null,
        );

        if ($result['ok']) {
            $this->Flash->success($result['message']);
        } else {
            $this->Flash->error($result['message']);
        }

        return $this->redirect(['action' => 'simulate', $match->get('id')]);
    }

    /**
     * The user directory.
     *
     * @return void
     */
    public function users(): void
    {
        $query = $this->Users->find()->contain(['Roles']);

        $role = (string)($this->request->getQuery('role') ?? '');
        if ($role !== '') {
            $query->where(['Roles.name' => $role]);
        }

        $query->orderBy(['Users.id' => 'DESC']);

        $users = $this->paginate($query, ['limit' => 20]);

        $this->set([
            'users' => $users,
            'role' => $role,
            'currentUser' => $this->currentUser(),
            'currentRole' => $this->currentUser()?->getRoleName(),
        ]);
    }

    /**
     * Change the role of a user.
     *
     * @return \Cake\Http\Response|null
     */
    /**
     * Change a user's password.
     *
     * @return \\Cake\\Http\\Response|null
     */
    public function changePassword()
    {
        $this->request->allowMethod(['post']);

        $users = $this->getTableLocator()->get('Users');
        $user = $users->get($this->request->getData('user_id'));
        $this->Authorization->authorize($user, 'manage');

        $newPassword = (string)$this->request->getData('password');
        if (strlen($newPassword) < 6) {
            $this->Flash->error('Password must be at least 6 characters.');

            return $this->redirect(['action' => 'users']);
        }

        $user->set('password', $newPassword);
        $user->set('plain_password', $newPassword);
        if ($users->save($user)) {
            $this->Flash->success(sprintf('Password changed for %s.', $user->get('username')));
        } else {
            $this->Flash->error('The password could not be changed.');
        }

        return $this->redirect(['action' => 'users']);
    }

    public function setRole()
    {
        $this->request->allowMethod(['post']);

        $users = $this->getTableLocator()->get('Users');
        $user = $users->get($this->request->getData('user_id'));
        $this->Authorization->authorize($user, 'manage');

        $roleId = (int)$this->request->getData('role_id');
        if (!array_key_exists($roleId, RoleRegistry::ID_MAP)) {
            $this->Flash->error('Unknown role.');

            return $this->redirect(['action' => 'users']);
        }

        $user->set('role_id', $roleId);
        if ($users->save($user)) {
            $this->Flash->success(sprintf('The role of %s was changed.', $user->get('username')));
        } else {
            $this->Flash->error('The role could not be changed.');
        }

        return $this->redirect(['action' => 'users']);
    }
}
