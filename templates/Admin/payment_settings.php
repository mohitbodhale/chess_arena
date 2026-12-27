<?php
/**
 * Configure the payment QR for players.
 *
 * @var \App\View\AppView $this
 * @var string|null $qrImagePath
 */

$this->assign('title', 'Payment settings');
?>
<div class="content-header">
    <div class="container-fluid">
        <span class="eyebrow">Wallet settings</span>
        <h1 style="font-size:1.5rem;margin:.35rem 0 0;">Payment settings</h1>
    </div>
</div>

<div class="container-fluid">
    <div class="card">
        <div class="card-body">
            <p class="muted">
                Upload the payment QR that players should scan for deposits. Only PNG, JPEG, or WebP images up to 5 MB are accepted.
            </p>

            <?php if ($qrImagePath !== null) : ?>
                <div class="mb-4">
                    <p class="tiny muted">Current payment QR</p>
                    <?= $this->Html->image('/' . $qrImagePath, [
                        'alt' => 'Current payment QR code',
                        'style' => 'width:min(300px,100%);height:auto;background:#fff;padding:.5rem;border:1px solid var(--line);border-radius:10px;',
                    ]) ?>
                </div>
            <?php else : ?>
                <p class="pill is-done mb-3">No payment QR has been configured</p>
            <?php endif; ?>

            <?= $this->Form->create(null, [
                'url' => ['controller' => 'Admin', 'action' => 'paymentSettings'],
                'type' => 'file',
            ]) ?>
            <div class="field">
                <?= $this->Form->label('qr_image', 'Payment QR image') ?>
                <?= $this->Form->file('qr_image', [
                    'class' => 'form-control',
                    'accept' => 'image/png,image/jpeg,image/webp',
                    'required' => true,
                ]) ?>
            </div>
            <button type="submit" class="btn-arena">
                <i class="fa fa-upload"></i> Save payment QR
            </button>
            <?= $this->Form->end() ?>
        </div>
    </div>
</div>
