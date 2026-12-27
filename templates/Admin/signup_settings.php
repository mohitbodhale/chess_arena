<?php
/**
 * Configure the signup bonus for new players.
 *
 * @var \App\View\AppView $this
 * @var bool $signupBonusEnabled
 */

$this->assign('title', 'Signup settings');
?>
<div class="content-header">
    <div class="container-fluid">
        <span class="eyebrow">Settings</span>
        <h1 style="font-size:1.5rem;margin:.35rem 0 0;">Signup bonus</h1>
    </div>
</div>

<div class="container-fluid">
    <div class="card">
        <div class="card-body">
            <h2 style="font-size:1.1rem;">New account signup bonus</h2>
            <p class="muted">
                When enabled, newly registered accounts receive a ₹1,000 wallet bonus. This does not affect existing accounts.
            </p>
            <?= $this->Form->create(null, [
                'url' => ['controller' => 'Admin', 'action' => 'saveSignupBonusSetting'],
            ]) ?>
            <?= $this->Form->control('signup_bonus_enabled', [
                'type' => 'checkbox',
                'label' => 'Give new accounts the ₹1,000 signup bonus',
                'checked' => $signupBonusEnabled,
                'value' => '1',
            ]) ?>
            <button type="submit" class="btn-arena mt-3">Save signup bonus setting</button>
            <?= $this->Form->end() ?>
        </div>
    </div>
</div>
