<?php
declare(strict_types=1);

namespace App\Controller;

use App\Rbac\RoleRegistry;
use App\Service\Tournament\WalletService;
use Cake\Event\EventInterface;

/**
 * Authentication and the player profile.
 */
class UsersController extends AppController
{
    /**
     * The landing page and the authentication screens are open to everybody.
     *
     * @param \Cake\Event\EventInterface $event The event.
     * @return void
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);

        $this->Authentication->addUnauthenticatedActions(['welcome', 'login', 'register', 'logout']);
    }

    /**
     * The cinematic landing page.
     *
     * @return void
     */
    public function welcome(): void
    {
        $this->viewBuilder()->setLayout('landing');

        $tournaments = $this->getTableLocator()->get('Tournaments');
        $users = $this->getTableLocator()->get('Users');
        $registrations = $this->getTableLocator()->get('TournamentRegistrations');

        $liveCount = $tournaments->find('live')->count();
        $openCount = $tournaments->find('open')->count();
        $playerCount = $users->find()
            ->innerJoinWith('Roles')
            ->where(['Roles.name' => RoleRegistry::PLAYER])
            ->count();
        $signupBonusEnabled = (bool)$this->getTableLocator()
            ->get('PaymentSettings')
            ->get(1)
            ->get('signup_bonus_enabled');

        $poolQuery = $tournaments->find()->where(['Tournaments.status' => 'Live']);
        $poolQuery->select(['total' => $poolQuery->func()->sum('prize_pool')]);
        $prizePool = round((float)($poolQuery->first()?->get('total') ?? 0), 2);

        $featured = $tournaments->find('open')
            ->contain(['Organizer'])
            ->orderBy(['Tournaments.prize_pool' => 'DESC', 'Tournaments.start_time' => 'ASC'])
            ->limit(6)
            ->all()
            ->toList();

        $topPlayers = [];
        $seen = [];
        $standings = $registrations->find()
            ->contain(['Users'])
            ->orderBy([
                'TournamentRegistrations.score' => 'DESC',
                'TournamentRegistrations.time_bonus' => 'DESC',
                'TournamentRegistrations.wins' => 'DESC',
            ])
            ->limit(80)
            ->all()
            ->toList();
        foreach ($standings as $entry) {
            $userId = (int)$entry->get('user_id');
            if (isset($seen[$userId])) {
                continue;
            }
            $seen[$userId] = true;
            $topPlayers[] = $entry;
            if (count($topPlayers) >= 6) {
                break;
            }
        }

        $this->set([
            'liveCount' => $liveCount,
            'openCount' => $openCount,
            'playerCount' => $playerCount,
            'prizePool' => $prizePool,
            'featured' => $featured,
            'topPlayers' => $topPlayers,
            'signupBonusEnabled' => $signupBonusEnabled,
            'currentUser' => $this->currentUser(),
            'currentRole' => $this->currentUser()?->getRoleName(),
        ]);
    }

    /**
     * Sign in.
     *
     * @return \Cake\Http\Response|null
     */
    public function login()
    {
        $this->request->allowMethod(['get', 'post']);

        if ($this->request->is('post')) {
            $identifier = trim((string)(
                $this->request->getData('identifier')
                ?? $this->request->getData('email')
                ?? ''
            ));
            $password = (string)$this->request->getData('password');
            $users = $this->getTableLocator()->get('Users');
            $user = $users->find('forAuth')
                ->where([
                    'OR' => [
                        'email' => $identifier,
                        'username' => $identifier,
                    ],
                ])
                ->first();
            if ($user !== null) {
                $hasher = new \Authentication\PasswordHasher\DefaultPasswordHasher();
                if ($hasher->check($password, (string)$user->password)) {
                    $this->Authentication->setIdentity($user);
                    $user->set('last_login_at', date('Y-m-d H:i:s'));
                    $users->save($user);
                    return $this->redirect($this->homeRouteFor($user));
                }
            }
            $this->Flash->error(__('Invalid email or password.'));
        }

        $this->set('currentUser', $this->currentUser());
    }

    /**
     * Create a player account.
     *
     * @return \Cake\Http\Response|null
     */
    public function register()
    {
        $users = $this->getTableLocator()->get('Users');
        $signupBonusEnabled = (bool)$this->getTableLocator()
            ->get('PaymentSettings')
            ->get(1)
            ->get('signup_bonus_enabled');
        $user = $users->newEmptyEntity();

        if ($this->request->is('post')) {
            $data = $this->request->getData();
            $data['role_id'] = 3;
            $data['rating'] = 1200;
            $data['deposit_balance'] = '0.00';
            $data['winnings_balance'] = '0.00';
            $data['status'] = 'Active';
            $data['plain_password'] = $data['password'] ?? '';

            $user = $users->patchEntity($user, $data);

            $user->set('plain_password', (string)($data['password'] ?? ''));

            if ($users->save($user)) {
                if ($signupBonusEnabled) {
                    $wallet = new WalletService();
                    $wallet->credit(
                        $user,
                        1000.00,
                        'signup_bonus',
                        'Welcome bonus',
                        null,
                        null,
                        false,
                    );
                    $users->save($user);
                    $this->Flash->success(__('Welcome to Chess Arena. Your bonus of ₹1,000 is ready to use.'));
                } else {
                    $this->Flash->success(__('Your Chess Arena account has been created.'));
                }

                return $this->redirect(['action' => 'login']);
            }

            $this->Flash->error(__('The account could not be created. Please review the form.'));
        }

        $this->set(compact('user', 'signupBonusEnabled'));
    }

    /**
     * Sign out.
     *
     * @return \Cake\Http\Response|null
     */
    public function logout()
    {
        $this->Authentication->logout();

        $this->Flash->success(__('You have been signed out.'));

        return $this->redirect(['action' => 'welcome']);
    }

    /**
     * The profile of the signed in player.
     *
     * @return void
     */
    public function dashboard(): void
    {
        $user = $this->currentUser();
        $registrations = $this->getTableLocator()->get('TournamentRegistrations');
        $wallet = new WalletService();

        $myContests = $registrations->find()
            ->where(['TournamentRegistrations.user_id' => $this->currentUserId()])
            ->contain(['Tournaments'])
            ->orderBy(['TournamentRegistrations.id' => 'DESC'])
            ->all()
            ->toList();

        $depositHistory = $this->getTableLocator()->get('DepositRequests')
            ->find()
            ->where(['DepositRequests.user_id' => $this->currentUserId()])
            ->orderBy(['DepositRequests.id' => 'DESC'])
            ->limit(50)
            ->all()
            ->toList();

        $withdrawalHistory = $this->getTableLocator()->get('WithdrawalRequests')
            ->find()
            ->where(['WithdrawalRequests.user_id' => $this->currentUserId()])
            ->orderBy(['WithdrawalRequests.id' => 'DESC'])
            ->limit(50)
            ->all()
            ->toList();

        $this->set([
            'user' => $user,
            'myContests' => $myContests,
            'ledger' => $wallet->ledger((int)$this->currentUserId()),
            'depositHistory' => $depositHistory,
            'withdrawalHistory' => $withdrawalHistory,
            'totalBalance' => $user?->getTotalBalance() ?? 0.0,
        ]);
    }

    /**
     * Show the withdrawal request form and the player's requests.
     *
     * @return void
     */
    public function withdraw(): void
    {
        $this->set([
            'user' => $this->currentUser(),
            'withdrawalRequests' => $this->getTableLocator()->get('WithdrawalRequests')
                ->find()
                ->where(['WithdrawalRequests.user_id' => $this->currentUserId()])
                ->orderBy(['WithdrawalRequests.id' => 'DESC'])
                ->limit(50)
                ->all()
                ->toList(),
        ]);
    }

    /**
     * Reserve wallet funds and create a withdrawal request.
     *
     * @return \Cake\Http\Response|null
     */
    public function requestWithdrawal()
    {
        $this->request->allowMethod(['post']);

        $amount = round((float)$this->request->getData('amount'), 2);
        if ($amount <= 0) {
            $this->Flash->error('Enter a withdrawal amount greater than zero.');

            return $this->redirect(['action' => 'withdraw']);
        }

        $payoutMethod = (string)$this->request->getData('payout_method');
        $payoutData = [
            'upi_id' => null,
            'account_holder' => null,
            'account_number' => null,
            'ifsc_code' => null,
        ];
        if ($payoutMethod === 'upi') {
            $upiId = trim((string)$this->request->getData('upi_id'));
            if ($upiId === '' || mb_strlen($upiId) > 100) {
                $this->Flash->error('Enter a UPI ID no longer than 100 characters.');

                return $this->redirect(['action' => 'withdraw']);
            }
            $payoutData['upi_id'] = $upiId;
        } elseif ($payoutMethod === 'bank') {
            $accountHolder = trim((string)$this->request->getData('account_holder'));
            $accountNumber = preg_replace('/\s+/', '', (string)$this->request->getData('account_number')) ?? '';
            $ifscCode = strtoupper(trim((string)$this->request->getData('ifsc_code')));
            if (
                $accountHolder === ''
                || mb_strlen($accountHolder) > 100
                || !preg_match('/^[0-9]{5,34}$/', $accountNumber)
                || !preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifscCode)
            ) {
                $this->Flash->error('Enter a valid account holder, bank account number, and 11-character IFSC code.');

                return $this->redirect(['action' => 'withdraw']);
            }
            $payoutData['account_holder'] = $accountHolder;
            $payoutData['account_number'] = $accountNumber;
            $payoutData['ifsc_code'] = $ifscCode;
        } else {
            $this->Flash->error('Choose UPI or bank account as the payout method.');

            return $this->redirect(['action' => 'withdraw']);
        }

        $users = $this->getTableLocator()->get('Users');
        $withdrawals = $this->getTableLocator()->get('WithdrawalRequests');
        $wallet = new WalletService();
        $connection = $users->getConnection();
        $withdrawal = $connection->transactional(function () use (
            $users,
            $withdrawals,
            $wallet,
            $amount,
            $payoutMethod,
            $payoutData,
        ) {
            $user = $users->find()
                ->where(['Users.id' => $this->currentUserId()])
                ->epilog('FOR UPDATE')
                ->first();
            if ($user === null || $user->getTotalBalance() < $amount) {
                return false;
            }

            $depositAmount = min((float)$user->get('deposit_balance'), $amount);
            $winningsAmount = round($amount - $depositAmount, 2);
            $request = $withdrawals->newEntity([
                'user_id' => $user->get('id'),
                'amount' => $amount,
                'deposit_amount' => $depositAmount,
                'winnings_amount' => $winningsAmount,
                'payout_method' => $payoutMethod,
                ...$payoutData,
                'status' => 'pending',
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            if (!$withdrawals->save($request)) {
                return false;
            }

            $reserved = $wallet->reserveWithdrawal($user, $amount, (int)$request->get('id'));
            if ($reserved === false || !$users->save($user)) {
                return false;
            }

            return $request;
        });

        if ($withdrawal === false) {
            $this->Flash->error('The withdrawal could not be submitted. Refresh your wallet balance and try again.');

            return $this->redirect(['action' => 'withdraw']);
        }

        $this->Flash->success('Withdrawal request submitted. The requested funds are reserved for admin review.');

        return $this->redirect(['action' => 'withdraw']);
    }

    /**
     * Show the deposit request form.
     *
     * @return void
     */
    public function deposit(): void
    {
        $user = $this->currentUser();
        $paymentSettings = $this->getTableLocator()->get('PaymentSettings')
            ->find()
            ->where(['id' => 1])
            ->first();
        $pending = $this->getTableLocator()->get('DepositRequests')
            ->find()
            ->where([
                'DepositRequests.user_id' => $this->currentUserId(),
                'DepositRequests.status' => 'pending',
            ])
            ->order(['DepositRequests.id' => 'DESC'])
            ->first();

        $this->set([
            'user' => $user,
            'pending' => $pending,
            'paymentQrPath' => $paymentSettings?->get('qr_image_path'),
        ]);
    }

    /**
     * Create a deposit request and show the payment QR code.
     *
     * @return \Cake\Http\Response|null
     */
    public function requestDeposit()
    {
        $this->request->allowMethod(['post']);

        $paymentSettings = $this->getTableLocator()->get('PaymentSettings')
            ->find()
            ->where(['id' => 1])
            ->first();
        if ($paymentSettings === null || $paymentSettings->get('qr_image_path') === null) {
            $this->Flash->error('Deposits are unavailable until an administrator configures the payment QR.');

            return $this->redirect(['action' => 'deposit']);
        }

        $data = $this->request->getData();
        $amount = (float)($data['amount'] ?? 0);

        if ($amount <= 0) {
            $this->Flash->error('Enter a valid amount.');

            return $this->redirect(['action' => 'deposit']);
        }

        $reference = 'CA-' . strtoupper(uniqid());

        $request = $this->getTableLocator()->get('DepositRequests')->newEntity([
            'user_id' => (int)$this->currentUserId(),
            'amount' => $amount,
            'upi_id' => null,
            'reference' => $reference,
            'status' => 'pending',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        if (!$this->getTableLocator()->get('DepositRequests')->save($request)) {
            $this->Flash->error('The deposit request could not be created.');

            return $this->redirect(['action' => 'deposit']);
        }

        $this->Flash->success('Deposit request created. Scan the payment QR, then submit your UTR or payment reference.');

        return $this->redirect(['action' => 'depositQr', $request->get('id')]);
    }

    /**
     * Show the QR code for a deposit request.
     *
     * @param string|null $id The deposit request id.
     * @return \Cake\Http\Response|null
     */
    public function depositQr(?string $id = null)
    {
        $request = $this->getTableLocator()->get('DepositRequests')
            ->find()
            ->where([
                'DepositRequests.id' => $id,
                'DepositRequests.user_id' => $this->currentUserId(),
            ])
            ->first();

        if ($request === null) {
            $this->Flash->error('Deposit request not found.');

            return $this->redirect(['action' => 'deposit']);
        }

        $paymentSettings = $this->getTableLocator()->get('PaymentSettings')
            ->find()
            ->where(['id' => 1])
            ->first();

        $this->set([
            'request' => $request,
            'paymentQrPath' => $paymentSettings?->get('qr_image_path'),
        ]);
    }

    /**
     * Save the UTR or payment reference supplied by the player.
     *
     * @param string|null $id The deposit request id.
     * @return \Cake\Http\Response|null
     */
    public function submitDepositUtr(?string $id = null)
    {
        $this->request->allowMethod(['post']);

        $request = $this->getTableLocator()->get('DepositRequests')
            ->find()
            ->where([
                'DepositRequests.id' => $id,
                'DepositRequests.user_id' => $this->currentUserId(),
                'DepositRequests.status' => 'pending',
            ])
            ->first();

        if ($request === null) {
            $this->Flash->error('Pending deposit request not found.');

            return $this->redirect(['action' => 'deposit']);
        }

        if (trim((string)$request->get('utr_number')) !== '') {
            $this->Flash->error('A payment reference has already been submitted for this request.');

            return $this->redirect(['action' => 'deposit']);
        }

        $utrNumber = trim((string)$this->request->getData('utr_number'));
        if ($utrNumber === '' || mb_strlen($utrNumber) > 100) {
            $this->Flash->error('Enter a payment reference no longer than 100 characters.');

            return $this->redirect(['action' => 'depositQr', $id]);
        }

        $requests = $this->getTableLocator()->get('DepositRequests');
        $duplicate = $requests->find()
            ->where([
                'DepositRequests.utr_number' => $utrNumber,
                'DepositRequests.id !=' => $request->get('id'),
            ])
            ->first();
        if ($duplicate !== null) {
            $this->Flash->error('That payment reference has already been submitted.');

            return $this->redirect(['action' => 'depositQr', $id]);
        }

        $request->set('utr_number', $utrNumber);
        if (!$requests->save($request)) {
            $this->Flash->error('The payment reference could not be saved. Please try again.');

            return $this->redirect(['action' => 'depositQr', $id]);
        }

        $this->Flash->success('Payment reference submitted. Your deposit will be credited after admin verification.');

        return $this->redirect(['action' => 'deposit']);
    }
}
