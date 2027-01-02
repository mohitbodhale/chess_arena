<?php
declare(strict_types=1);

namespace App\Controller;

use App\Rbac\RoleRegistry;
use App\Service\Tournament\WalletService;
use Cake\Event\EventInterface;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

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

        $this->Authentication->addUnauthenticatedActions(['welcome', 'login', 'register', 'logout', 'checkAvailability']);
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
            $pictureUpload = $this->request->getUploadedFile('profile_picture');
            $data['role_id'] = 3;
            $data['rating'] = 1200;
            $data['deposit_balance'] = '0.00';
            $data['winnings_balance'] = '0.00';
            $data['status'] = 'Active';
            $data['plain_password'] = $data['password'] ?? '';
            unset($data['profile_picture']);

            $user = $users->newEmptyEntity();

            // Server-side availability pre-check (works even if JS is disabled).
            $username = trim((string)($data['username'] ?? ''));
            $email = trim((string)($data['email'] ?? ''));
            $errors = [];
            if ($username !== '') {
                $taken = $users->find()
                    ->where(['LOWER(Users.username) =' => mb_strtolower($username)])
                    ->count();
                if ($taken > 0) {
                    $errors['username'] = ['That username is already taken.'];
                }
            }
            if ($email !== '') {
                $taken = $users->find()
                    ->where(['LOWER(Users.email) =' => mb_strtolower($email)])
                    ->count();
                if ($taken > 0) {
                    $errors['email'] = ['That email is already registered.'];
                }
            }
            if ($errors !== []) {
                $user = $users->patchEntity($user, $data);
                foreach ($errors as $field => $messages) {
                    foreach ($messages as $message) {
                        $user->setError($field, $message);
                    }
                }

                $this->set(compact('user', 'signupBonusEnabled'));

                return;
            }

            $picture = $this->readProfilePicture($pictureUpload);
            if ($picture['error'] !== null) {
                $errors['profile_picture'] = [$picture['error']];
            }

            $user = $users->patchEntity($user, $data);

            $user->set('plain_password', (string)($data['password'] ?? ''));

            foreach ($errors as $field => $messages) {
                foreach ($messages as $message) {
                    $user->setError($field, $message);
                }
            }

            $storedPicturePath = null;
            if (
                $user->getErrors() === []
                && $picture['contents'] !== null
                && $picture['extension'] !== null
            ) {
                $storedPicture = $this->storeProfilePicture($picture['contents'], $picture['extension']);
                $storedPicturePath = $storedPicture['path'];
                $user->set('profile_picture', $storedPicture['filename']);
            }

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

            if ($storedPicturePath !== null && is_file($storedPicturePath)) {
                unlink($storedPicturePath);
            }
            $this->Flash->error(__('The account could not be created. Please review the form.'));
        }

        $this->set(compact('user', 'signupBonusEnabled'));
    }

    /**
     * Validate and read an optional profile-picture upload.
     *
     * @param \Psr\Http\Message\UploadedFileInterface|null $upload The upload.
     * @return array{contents: string|null, extension: string|null, error: string|null}
     */
    protected function readProfilePicture(?UploadedFileInterface $upload): array
    {
        if ($upload === null || $upload->getError() === UPLOAD_ERR_NO_FILE) {
            return ['contents' => null, 'extension' => null, 'error' => null];
        }
        if ($upload->getError() !== UPLOAD_ERR_OK) {
            return ['contents' => null, 'extension' => null, 'error' => 'The profile picture could not be uploaded.'];
        }
        if (($upload->getSize() ?? 0) > 2 * 1024 * 1024) {
            return ['contents' => null, 'extension' => null, 'error' => 'Choose an image no larger than 2 MB.'];
        }

        $stream = $upload->getStream();
        $stream->rewind();
        $contents = $stream->getContents();
        if (strlen($contents) > 2 * 1024 * 1024) {
            return ['contents' => null, 'extension' => null, 'error' => 'Choose an image no larger than 2 MB.'];
        }

        $image = getimagesizefromstring($contents);
        $extensions = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        $mimeType = is_array($image) ? (string)($image['mime'] ?? '') : '';
        if (!isset($extensions[$mimeType])) {
            return [
                'contents' => null,
                'extension' => null,
                'error' => 'Choose a valid JPEG, PNG, or WebP image.',
            ];
        }

        return ['contents' => $contents, 'extension' => $extensions[$mimeType], 'error' => null];
    }

    /**
     * Store a validated profile picture using a server-generated filename.
     *
     * @param string $contents Image contents.
     * @param string $extension Validated image extension.
     * @return array{filename: string, path: string}
     */
    protected function storeProfilePicture(string $contents, string $extension): array
    {
        $uploadDirectory = WWW_ROOT . 'uploads' . DIRECTORY_SEPARATOR . 'profile-pictures';
        if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
            throw new RuntimeException('The profile-picture upload directory could not be created.');
        }

        $filename = bin2hex(random_bytes(16)) . '.' . $extension;
        $path = $uploadDirectory . DIRECTORY_SEPARATOR . $filename;
        $written = file_put_contents($path, $contents, LOCK_EX);
        if ($written !== strlen($contents)) {
            if (is_file($path)) {
                unlink($path);
            }
            throw new RuntimeException('The profile picture could not be stored.');
        }

        return ['filename' => $filename, 'path' => $path];
    }

    /**
     * Check whether a username and/or email is still available.
     *
     * Used by the registration form for real-time availability feedback. The
     * check is case-insensitive, matching how the unique rules enforce it.
     *
     * @return \Cake\Http\Response
     */
    public function checkAvailability(): \Cake\Http\Response
    {
        $users = $this->getTableLocator()->get('Users');
        $username = trim((string)($this->request->getQuery('username') ?? ''));
        $email = trim((string)($this->request->getQuery('email') ?? ''));

        $usernameAvailable = true;
        $emailAvailable = true;

        // Case-insensitive lookups, matching the unique rules used on save.
        if ($username !== '') {
            $taken = $users->find()
                ->where(['LOWER(Users.username) =' => mb_strtolower($username)])
                ->count();
            $usernameAvailable = $taken === 0;
        }
        if ($email !== '') {
            $taken = $users->find()
                ->where(['LOWER(Users.email) =' => mb_strtolower($email)])
                ->count();
            $emailAvailable = $taken === 0;
        }

        $payload = [
            'username' => $username,
            'email' => $email,
            'username_available' => $usernameAvailable,
            'email_available' => $emailAvailable,
        ];

        return $this->jsonResponse($payload);
    }

    /**
     * Build a JSON response.
     *
     * @param array<string, mixed> $payload The payload.
     * @return \Cake\Http\Response
     */
    protected function jsonResponse(array $payload): \Cake\Http\Response
    {
        return $this->response
            ->withType('application/json')
            ->withStringBody((string)json_encode($payload, JSON_THROW_ON_ERROR));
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
     * View and update the signed-in user's profile.
     *
     * @return \Cake\Http\Response|null
     */
    public function profile()
    {
        $this->request->allowMethod(['get', 'post']);
        $userId = $this->currentUserId();
        if ($userId === null) {
            return $this->redirect(['action' => 'login']);
        }

        $users = $this->getTableLocator()->get('Users');
        $user = $users->get($userId);
        $this->Authorization->authorize($user, 'view');

        if ($this->request->is('post')) {
            $existingPicture = $user->get('profile_picture');
            $pictureUpload = $this->request->getUploadedFile('profile_picture');
            $picture = $this->readProfilePicture($pictureUpload);
            $mobile = trim((string)($this->request->getData('mobile') ?? ''));
            $user = $users->patchEntity(
                $user,
                ['mobile' => $mobile],
                ['fields' => ['mobile']],
            );

            if ($picture['error'] !== null) {
                $user->setError('profile_picture', $picture['error']);
            }

            $storedPicturePath = null;
            if (
                $user->getErrors() === []
                && $picture['contents'] !== null
                && $picture['extension'] !== null
            ) {
                $storedPicture = $this->storeProfilePicture($picture['contents'], $picture['extension']);
                $storedPicturePath = $storedPicture['path'];
                $user->set('profile_picture', $storedPicture['filename']);
            }

            if ($user->getErrors() === [] && $users->save($user)) {
                $this->Flash->success(__('Your profile has been updated.'));

                return $this->redirect(['action' => 'profile']);
            }

            if ($storedPicturePath !== null && is_file($storedPicturePath)) {
                unlink($storedPicturePath);
                $user->set('profile_picture', $existingPicture);
            }
            $this->Flash->error(__('Your profile could not be updated. Please review the form.'));
        }

        $registrations = $this->getTableLocator()->get('TournamentRegistrations');
        $summaryQuery = $registrations->find();
        $summary = $summaryQuery
            ->select([
                'contest_count' => $summaryQuery->func()->count('*'),
                'wins' => $summaryQuery->func()->sum('wins'),
                'draws' => $summaryQuery->func()->sum('draws'),
                'losses' => $summaryQuery->func()->sum('losses'),
            ])
            ->where(['TournamentRegistrations.user_id' => $userId])
            ->first();

        $this->set([
            'user' => $user,
            'contestCount' => (int)($summary?->get('contest_count') ?? 0),
            'wins' => (int)($summary?->get('wins') ?? 0),
            'draws' => (int)($summary?->get('draws') ?? 0),
            'losses' => (int)($summary?->get('losses') ?? 0),
        ]);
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
