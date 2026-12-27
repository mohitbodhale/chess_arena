<?php
/**
 * Request a wallet deposit.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\User $user
 * @var \App\Model\Entity\DepositRequest|null $pending
 * @var string|null $paymentQrPath
 */

$this->assign('title', 'Add money to wallet');
?>
<div class="shell" style="padding-top:2rem;">
    <div class="d-flex flex-wrap justify-content-between align-items-end mb-4">
        <div>
            <span class="eyebrow">Wallet · Deposit</span>
            <h1 style="font-size:1.9rem;margin:.4rem 0 .2rem;">Add money</h1>
            <p class="muted" style="margin:0;">
                Current deposit balance <strong>₹<?= number_format((float)$user->get('deposit_balance'), 2) ?></strong>
            </p>
        </div>
        <a class="btn-arena" href="<?= $this->Url->build('/users/dashboard') ?>">
            <i class="fa fa-arrow-left"></i> Back to wallet
        </a>
        <a class="btn-arena is-ghost" href="<?= $this->Url->build('/users/dashboard#deposit-history') ?>">
            <i class="fa fa-history"></i> View history
        </a>
    </div>

    <?php if ($pending !== null && $pending->isPending()) : ?>
        <div class="card">
            <div class="card-header">
                <h3 class="card-title">Pending deposit request</h3>
            </div>
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <span>Amount</span>
                    <span class="mono">₹<?= number_format((float)$pending->get('amount'), 2) ?></span>
                </div>
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <span>Reference</span>
                    <span class="mono tiny"><?= h((string)$pending->get('reference')) ?></span>
                </div>
                <div class="d-flex justify-content-between align-items-center">
                    <span>Status</span>
                    <span class="pill is-open">
                        <?= $pending->get('utr_number') ? 'Awaiting admin verification' : 'Awaiting payment reference' ?>
                    </span>
                </div>
                <?php if ($pending->get('utr_number')) : ?>
                    <div class="d-flex justify-content-between align-items-center mt-3">
                        <span>Payment reference</span>
                        <span class="mono tiny"><?= h((string)$pending->get('utr_number')) ?></span>
                    </div>
                <?php endif; ?>
                <p class="tiny muted mt-3">
                    <?php if ($pending->get('utr_number')) : ?>
                        Your payment reference is submitted. Your balance will be credited after an administrator verifies it.
                    <?php else : ?>
                        Scan the admin payment QR, pay the requested amount, then submit your UTR or payment reference.
                        Your balance will be credited after an administrator verifies it.
                    <?php endif; ?>
                </p>
                <div class="d-flex flex-wrap" style="gap:.6rem;">
                    <?php if ($pending->get('utr_number')) : ?>
                        <span class="pill is-open mt-2">Payment reference submitted</span>
                    <?php else : ?>
                        <a class="btn-arena mt-2" href="<?= $this->Url->build(['controller' => 'Users', 'action' => 'depositQr', $pending->get('id')]) ?>">
                            <i class="fa fa-qrcode"></i> View QR and submit UTR
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php else : ?>
        <div class="card">
            <div class="card-header">
                <h3 class="card-title">Request deposit</h3>
            </div>
            <div class="card-body">
                <?php if ($paymentQrPath === null) : ?>
                    <p class="muted mb-0">Deposits are temporarily unavailable while an administrator configures the payment QR.</p>
                <?php else : ?>
                    <p class="tiny muted">
                        Enter the amount you want to add. After creating the request, scan the admin payment QR,
                        complete payment, and submit the UTR or payment reference for verification.
                    </p>
                    <?= $this->Form->create(null, ['url' => ['controller' => 'Users', 'action' => 'requestDeposit']]) ?>
                    <div class="field mb-3">
                        <?= $this->Form->label('amount', 'Amount (₹)') ?>
                        <?= $this->Form->number('amount', [
                            'class' => 'form-control',
                            'placeholder' => '100',
                            'step' => '1',
                            'min' => '1',
                            'required' => true,
                        ]) ?>
                    </div>
                    <button type="submit" class="btn-arena">
                        <i class="fa fa-qrcode"></i> Create deposit request
                    </button>
                    <?= $this->Form->end() ?>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>
