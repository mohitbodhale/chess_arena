<?php
/**
 * Show the QR code for a deposit request.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\DepositRequest $request
 * @var string|null $paymentQrPath
 */

$this->assign('title', 'Deposit QR code');
?>
<div class="shell" style="padding-top:2rem;">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4">
        <div>
            <span class="eyebrow">Wallet · Deposit</span>
            <h1 style="font-size:1.9rem;margin:.4rem 0 .2rem;">Pay with QR</h1>
            <p class="muted" style="margin:0;">
                Request <strong>#<?= (int)$request->get('id') ?></strong> ·
                ₹<?= number_format((float)$request->get('amount'), 2) ?>
            </p>
        </div>
        <a class="btn-arena" href="<?= $this->Url->build('/users/dashboard') ?>">
            <i class="fa fa-arrow-left"></i> Back to wallet
        </a>
    </div>

    <div class="row">
        <div class="col-lg-4">
            <div class="card surface surface-pad">
                <h3 style="margin:0 0 .5rem;font-size:1.05rem;">Scan to pay</h3>
                <?php if ($paymentQrPath !== null) : ?>
                    <div class="text-center mb-3">
                        <?= $this->Html->image('/' . $paymentQrPath, [
                            'alt' => 'Admin payment QR code',
                            'style' => 'width:min(260px,100%);height:auto;border:1px solid var(--line);border-radius:8px;background:#fff;',
                        ]) ?>
                    </div>
                <?php else : ?>
                    <p class="muted">The payment QR is not configured. Please contact an administrator.</p>
                <?php endif; ?>
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span>Amount</span>
                    <span class="mono">₹<?= number_format((float)$request->get('amount'), 2) ?></span>
                </div>
                <p class="tiny muted mt-3">
                    Enter the amount shown above in your payment app. Your balance is credited only after an administrator verifies the payment reference.
                </p>
                <a class="btn-arena is-ghost mt-2" href="<?= $this->Url->build(['controller' => 'Users', 'action' => 'deposit']) ?>">
                    Back
                </a>
            </div>
        </div>
        <div class="col-lg-8">
            <div class="card surface surface-pad">
                <h3 style="margin:0 0 .5rem;font-size:1.05rem;">Submit payment reference</h3>
                <p class="tiny muted">After completing payment, enter the UTR or transaction reference shown in your UPI app.</p>
                <?php if ($request->get('utr_number')) : ?>
                    <div class="field">
                        <label>Submitted payment reference</label>
                        <p class="mono"><?= h((string)$request->get('utr_number')) ?></p>
                        <p class="tiny muted">This reference is awaiting admin verification and cannot be changed.</p>
                    </div>
                <?php endif; ?>
                <?php if ($request->isPending() && !$request->get('utr_number')) : ?>
                    <?= $this->Form->create(null, [
                        'url' => ['controller' => 'Users', 'action' => 'submitDepositUtr', $request->get('id')],
                    ]) ?>
                    <div class="field">
                        <?= $this->Form->label('utr_number', 'UTR / payment reference number') ?>
                        <?= $this->Form->text('utr_number', [
                            'class' => 'form-control',
                            'maxlength' => 100,
                            'required' => true,
                            'value' => (string)($request->get('utr_number') ?? ''),
                            'placeholder' => 'Enter the transaction reference from your payment app',
                        ]) ?>
                    </div>
                    <button type="submit" class="btn-arena">
                        <i class="fa fa-paper-plane"></i> Submit for verification
                    </button>
                    <?= $this->Form->end() ?>
                <?php elseif ($request->isPending()) : ?>
                    <span class="pill is-open">Awaiting admin verification</span>
                <?php else : ?>
                    <span class="pill <?= $request->isApproved() ? 'is-live' : 'is-done' ?>">
                        <?= $request->isApproved() ? 'Deposit approved' : 'Deposit rejected' ?>
                    </span>
                <?php endif; ?>
                <hr>
                <h3 style="margin:0 0 .5rem;font-size:1.05rem;">Request details</h3>
                <table class="table mb-0" style="width:100%;">
                    <tbody>
                    <tr>
                        <th>Amount</th>
                        <td class="mono">₹<?= number_format((float)$request->get('amount'), 2) ?></td>
                    </tr>
                    <tr>
                        <th>Request reference</th>
                        <td class="mono tiny"><?= h((string)$request->get('reference')) ?></td>
                    </tr>
                    <tr>
                        <th>Note</th>
                        <td class="tiny">Chess Arena deposit #<?= (int)$request->get('id') ?></td>
                    </tr>
                    <tr>
                        <th>Status</th>
                        <td>
                            <span class="pill <?= $request->isPending() ? 'is-open' : ($request->isApproved() ? 'is-live' : 'is-done') ?>">
                                <?= $request->isPending() ? ($request->get('utr_number') ? 'Awaiting admin verification' : 'Awaiting payment reference') : ($request->isApproved() ? 'Approved' : 'Rejected') ?>
                            </span>
                        </td>
                    </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
