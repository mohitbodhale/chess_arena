<?php
/**
 * The signed-in user's player profile.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\User $user
 * @var int $contestCount
 * @var int $wins
 * @var int $draws
 * @var int $losses
 */

$this->assign('title', 'My profile');
$picture = (string)($user->get('profile_picture') ?? '');
$username = (string)$user->get('username');
?>
<div class="shell profile-page">
    <div class="profile-page__heading">
        <span class="eyebrow">Player profile</span>
        <h1>Your Chess Arena card</h1>
        <p class="muted">Your player details and tournament record, all in one place.</p>
    </div>

    <div class="row">
        <div class="col-lg-4 mb-3">
            <section class="surface surface-pad h-100 text-center">
                <div class="profile-avatar">
                    <?php if ($picture !== '') : ?>
                        <img src="<?= h($this->Url->build('/uploads/profile-pictures/' . rawurlencode($picture))) ?>"
                             alt="<?= h($username) ?> profile picture"
                             class="profile-avatar__image">
                    <?php else : ?>
                        <?= h($user->getInitials()) ?>
                    <?php endif; ?>
                </div>
                <h2 class="profile-card__name"><?= h($username) ?></h2>
                <span class="pill is-open"><?= h((string)$user->getRoleName()) ?></span>
                <div class="profile-rating">
                    <span class="section-label">Arena rating</span>
                    <div class="profile-rating__value">
                        <?= number_format((int)$user->get('rating')) ?>
                    </div>
                </div>
            </section>
        </div>

        <div class="col-lg-8 mb-3">
            <section class="surface surface-pad h-100">
                <div class="d-flex flex-wrap justify-content-between align-items-start mb-3">
                    <div>
                        <span class="section-label">Player details</span>
                        <h2 class="profile-section-title">Your account at a glance</h2>
                    </div>
                    <span class="pill <?= $user->get('status') === 'Active' ? 'is-live' : 'is-done' ?>">
                        <?= h((string)$user->get('status')) ?>
                    </span>
                </div>
                <div class="row">
                    <div class="col-sm-6 mb-3">
                        <span class="section-label">Email</span>
                        <div><?= h((string)$user->get('email')) ?></div>
                    </div>
                    <div class="col-sm-6 mb-3">
                        <span class="section-label">Mobile</span>
                        <div><?= h((string)($user->get('mobile') ?: 'Not added')) ?></div>
                    </div>
                    <div class="col-sm-6">
                        <span class="section-label">Contests joined</span>
                        <div><?= number_format($contestCount) ?></div>
                    </div>
                    <div class="col-sm-6">
                        <span class="section-label">Match record</span>
                        <div><?= number_format($wins) ?> wins · <?= number_format($draws) ?> draws ·
                            <?= number_format($losses) ?> losses</div>
                    </div>
                </div>
            </section>
        </div>
    </div>

    <div class="row">
        <div class="col-lg-8 mb-3">
            <section class="surface surface-pad h-100">
                <span class="section-label">Your tournament record</span>
                <h2 class="profile-section-title">Progress in the arena</h2>
                <div class="row text-center">
                    <?php
                    $profileStats = [
                        ['Contests', $contestCount],
                        ['Wins', $wins],
                        ['Draws', $draws],
                        ['Losses', $losses],
                    ];
                    foreach ($profileStats as [$label, $value]) :
                        ?>
                        <div class="col-6 col-md-3 mb-2">
                            <div class="profile-stat">
                                <strong class="profile-stat__value">
                                    <?= number_format($value) ?>
                                </strong>
                                <span class="tiny muted"><?= h($label) ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        </div>

        <div class="col-lg-4 mb-3">
            <section class="surface surface-pad">
                <span class="section-label">Profile settings</span>
                <h2 class="profile-section-title">Keep it up to date</h2>
                <p class="tiny muted">Your mobile number is optional. Upload a JPEG, PNG, or WebP image up to 2 MB.</p>

                <?= $this->Form->create($user, [
                    'type' => 'file',
                    'method' => 'post',
                    'enctype' => 'multipart/form-data',
                ]) ?>
                <div class="field">
                    <?= $this->Form->label('mobile', 'Mobile number (optional)') ?>
                    <?= $this->Form->text('mobile', [
                        'class' => 'form-control',
                        'placeholder' => '+91 98765 43210',
                        'autocomplete' => 'tel',
                        'inputmode' => 'tel',
                    ]) ?>
                    <?php $mobileError = $user->getError('mobile'); ?>
                    <?php if (!empty($mobileError['phone'])) : ?>
                        <div class="error"><?= h((string)$mobileError['phone']) ?></div>
                    <?php endif; ?>
                </div>
                <div class="field">
                    <?= $this->Form->label('profile_picture', 'Profile picture') ?>
                    <?= $this->Form->file('profile_picture', [
                        'class' => 'form-control',
                        'accept' => 'image/jpeg,image/png,image/webp',
                    ]) ?>
                    <?php $pictureError = $user->getError('profile_picture'); ?>
                    <?php if ($pictureError !== []) : ?>
                        <div class="error"><?= h((string)reset($pictureError)) ?></div>
                    <?php endif; ?>
                </div>
                <button type="submit" class="btn-arena" style="width:100%;">
                    Save profile <i class="fa fa-check ml-2"></i>
                </button>
                <?= $this->Form->end() ?>
            </section>
        </div>
    </div>
</div>
