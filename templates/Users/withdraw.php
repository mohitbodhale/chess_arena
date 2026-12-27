<?php
/**
 * Request a manual wallet withdrawal.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\User $user
 * @var array<\App\Model\Entity\WithdrawalRequest> $withdrawalRequests
 */

$this->assign('title', 'Withdraw money');
$totalBalance = $user->getTotalBalance();
?>
<div class="shell" style="padding-top:2rem;">
    <div class="d-flex flex-wrap justify-content-between align-items-end mb-4">
        <div>
            <span class="eyebrow">Wallet · Withdrawal</span>
            <h1 style="font-size:1.9rem;margin:.4rem 0 .2rem;">Withdraw money</h1>
            <p class="muted" style="margin:0;">
                Available balance <strong>₹<?= number_format($totalBalance, 2) ?></strong>
            </p>
        </div>
        <a class="btn-arena is-ghost" href="<?= $this->Url->build('/users/dashboard') ?>">
            <i class="fa fa-arrow-left"></i> Back to wallet
        </a>
    </div>

    <div class="card">
        <div class="card-header">
            <h3 class="card-title">Request a payout</h3>
        </div>
        <div class="card-body">
            <p class="tiny muted">
                You can withdraw from your deposit and winnings balances. Requested funds are reserved until an admin reviews
                the request. Rejected requests return the funds to their original balances.
            </p>
            <?= $this->Form->create(null, ['url' => ['controller' => 'Users', 'action' => 'requestWithdrawal']]) ?>
            <div class="field mb-3">
                <?= $this->Form->label('amount', 'Amount (₹)') ?>
                <?= $this->Form->number('amount', [
                    'class' => 'form-control',
                    'step' => '0.01',
                    'min' => '0.01',
                    'max' => number_format($totalBalance, 2, '.', ''),
                    'required' => true,
                ]) ?>
            </div>
            <div class="field mb-3">
                <?= $this->Form->label('payout_method', 'Payout method') ?>
                <?= $this->Form->select('payout_method', [
                    'upi' => 'UPI ID',
                    'bank' => 'Bank account',
                ], ['class' => 'form-control', 'required' => true]) ?>
            </div>
            <div class="field mb-3">
                <?= $this->Form->label('upi_id', 'UPI ID (for UPI payouts)') ?>
                <?= $this->Form->text('upi_id', [
                    'class' => 'form-control',
                    'maxlength' => 100,
                    'placeholder' => 'name@bank',
                    'autocomplete' => 'off',
                ]) ?>
            </div>
            <div class="field mb-3">
                <?= $this->Form->label('account_holder', 'Bank account holder name') ?>
                <?= $this->Form->text('account_holder', [
                    'class' => 'form-control',
                    'maxlength' => 100,
                    'autocomplete' => 'name',
                ]) ?>
            </div>
            <div class="field mb-3">
                <?= $this->Form->label('account_number', 'Bank account number') ?>
                <?= $this->Form->text('account_number', [
                    'class' => 'form-control',
                    'maxlength' => 50,
                    'autocomplete' => 'off',
                ]) ?>
            </div>
            <div class="field mb-3">
                <?= $this->Form->label('ifsc_code', 'IFSC code') ?>
                <?= $this->Form->text('ifsc_code', [
                    'class' => 'form-control',
                    'maxlength' => 11,
                    'autocomplete' => 'off',
                ]) ?>
            </div>
            <button type="submit" class="btn-arena">
                <i class="fa fa-paper-plane"></i> Submit withdrawal request
            </button>
            <?= $this->Form->end() ?>
        </div>
    </div>

    <div class="card mt-3">
        <div class="card-header">
            <h3 class="card-title">Your withdrawal requests</h3>
        </div>
        <div class="card-body p-0">
            <?php if ($withdrawalRequests === []) : ?>
                <p class="muted" style="padding:1.2rem 1.3rem;">No withdrawal requests yet.</p>
            <?php else : ?>
                <div class="table-responsive">
                    <table class="table mb-0">
                        <thead>
                        <tr>
                            <th>Date</th>
                            <th>Amount</th>
                            <th>Payout method</th>
                            <th>Status</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($withdrawalRequests as $withdrawal) : ?>
                            <?php
                            $status = (string)$withdrawal->get('status');
                            $statusClass = match ($status) {
                                'paid' => 'is-live',
                                'rejected' => 'is-done',
                                default => 'is-open',
                            };
                            ?>
                            <tr>
                                <td class="tiny muted"><?= h((string)($withdrawal->get('created_at')?->format('d M, Y H:i') ?? '')) ?></td>
                                <td class="mono">₹<?= number_format((float)$withdrawal->get('amount'), 2) ?></td>
                                <td><?= h(ucfirst((string)$withdrawal->get('payout_method'))) ?></td>
                                <td><span class="pill <?= $statusClass ?>"><?= h(ucfirst($status)) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
