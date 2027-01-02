<?php
/**
 * The registration screen.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\User $user
 * @var bool $signupBonusEnabled
 */

$this->assign('title', 'Create account');
?>
<div class="auth-screen">
    <div class="auth-card">
        <a class="brand mb-4" href="<?= $this->Url->build('/') ?>">
            <span class="brand-mark">♞</span>
            Chess Arena
        </a>
        <h1>Create your seat</h1>
        <p class="lead">
            <?= $signupBonusEnabled
                ? 'New accounts receive a ₹1,000 bonus in the wallet.'
                : 'Create an account to join Chess Arena and enter tournaments.' ?>
        </p>

        <?= $this->Form->create($user, [
            'class' => 'needs-validation',
            'novalidate' => true,
            'enctype' => 'multipart/form-data',
        ]) ?>
        <div class="field">
            <?= $this->Form->label('username', 'Handle') ?>
            <?= $this->Form->text('username', [
                'class' => 'form-control',
                'placeholder' => 'knight_rider',
                'autocomplete' => 'nickname',
                'required' => true,
            ]) ?>
            <?php $usernameError = $user->getError('username'); ?>
            <?php if (!empty($usernameError[0])) : ?>
                <div class="error"><?= h((string)$usernameError[0]) ?></div>
            <?php endif; ?>
        </div>
        <div class="field">
            <?= $this->Form->label('email', 'Email') ?>
            <?= $this->Form->email('email', [
                'class' => 'form-control',
                'placeholder' => 'you@example.com',
                'autocomplete' => 'email',
                'required' => true,
            ]) ?>
            <?php $emailError = $user->getError('email'); ?>
            <?php if (!empty($emailError[0])) : ?>
                <div class="error"><?= h((string)$emailError[0]) ?></div>
            <?php endif; ?>
        </div>
        <div class="field">
            <?= $this->Form->label('mobile', 'Mobile number (optional)') ?>
            <?= $this->Form->text('mobile', [
                'class' => 'form-control',
                'placeholder' => '+91 98765 43210',
                'autocomplete' => 'tel',
                'inputmode' => 'tel',
            ]) ?>
            <?php $mobileError = $user->getError('mobile'); ?>
            <?php if (!empty($mobileError[0])) : ?>
                <div class="error"><?= h((string)$mobileError[0]) ?></div>
            <?php endif; ?>
        </div>
        <div class="field">
            <?= $this->Form->label('profile_picture', 'Profile picture (optional)') ?>
            <?= $this->Form->file('profile_picture', [
                'class' => 'form-control',
                'accept' => 'image/jpeg,image/png,image/webp',
            ]) ?>
            <small class="tiny muted">JPEG, PNG, or WebP · up to 2 MB</small>
            <?php $pictureError = $user->getError('profile_picture'); ?>
            <?php if (!empty($pictureError[0])) : ?>
                <div class="error"><?= h((string)$pictureError[0]) ?></div>
            <?php endif; ?>
        </div>
        <div class="field">
            <?= $this->Form->label('password', 'Password') ?>
            <?= $this->Form->password('password', [
                'class' => 'form-control',
                'placeholder' => 'At least 6 characters',
                'autocomplete' => 'new-password',
                'required' => true,
            ]) ?>
            <?php $passwordError = $user->getError('password'); ?>
            <?php if (!empty($passwordError[0])) : ?>
                <div class="error"><?= h((string)$passwordError[0]) ?></div>
            <?php endif; ?>
        </div>
        <button type="submit" class="btn-arena" style="width:100%;">
            Create account <i class="fa fa-bolt ml-2"></i>
        </button>
        <?= $this->Form->end() ?>

        <p class="auth-switch">
            Already registered?
            <a href="<?= $this->Url->build('/users/login') ?>">Sign in</a>
        </p>
    </div>
</div>
<?= $this->Html->script('register-availability.js') ?>
