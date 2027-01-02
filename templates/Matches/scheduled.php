<?php
/**
 * Waiting room for a match that has been paired but not started.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\ArenaMatch $match
 * @var bool $canStart
 */

$this->assign('title', 'Scheduled match');
$scheduledAt = $match->get('scheduled_at');
$scheduledTimestamp = $scheduledAt === null ? false : strtotime((string)$scheduledAt);
$whiteName = (string)($match->get('white_player')['username'] ?? 'White');
$blackName = (string)($match->get('black_player')['username'] ?? 'Black');
$whitePicture = (string)($match->get('white_player')['profile_picture'] ?? '');
$blackPicture = (string)($match->get('black_player')['profile_picture'] ?? '');
?>
<div class="shell" style="padding-top:2rem;padding-bottom:3rem;">
    <div class="surface surface-pad" style="max-width:640px;margin:0 auto;text-align:center;">
        <span class="eyebrow">Match #<?= (int)$match->get('id') ?></span>
        <h1 style="margin:.5rem 0;">Your match is scheduled</h1>
        <div class="d-flex justify-content-center align-items-center" style="gap:.75rem;">
            <?php foreach ([[$whiteName, $whitePicture], [$blackName, $blackPicture]] as [$playerName, $picture]) : ?>
                <span class="avatar" style="width:36px;height:36px;border-radius:10px;display:grid;place-items:center;background:var(--bg-elev-2);border:1px solid var(--line);">
                    <?php if ($picture !== '') : ?>
                        <img src="<?= h($this->Url->build('/uploads/profile-pictures/' . rawurlencode($picture))) ?>"
                             alt="<?= h($playerName) ?>" style="width:100%;height:100%;object-fit:cover;border-radius:inherit;">
                    <?php else : ?>
                        <?= h(strtoupper(substr($playerName, 0, 2))) ?>
                    <?php endif; ?>
                </span>
                <strong><?= h($playerName) ?></strong>
                <?php if ($playerName === $whiteName) : ?><span class="muted">vs</span><?php endif; ?>
            <?php endforeach; ?>
        </div>
        <?php if ($scheduledTimestamp !== false) : ?>
            <p>
                Both players can join at
                <strong><?= h(date('l, F j, Y \a\t g:i A', $scheduledTimestamp)) ?></strong>.
            </p>
        <?php else : ?>
            <p class="muted">The match time has not been assigned yet.</p>
        <?php endif; ?>

        <?php if ($canStart) : ?>
            <?= $this->Form->postLink(
                'Join and start match',
                ['controller' => 'Matches', 'action' => 'start', $match->get('id')],
                ['class' => 'btn-arena'],
            ) ?>
        <?php else : ?>
            <p class="tiny muted">The start button will be available when the scheduled slot begins.</p>
        <?php endif; ?>

        <p class="mt-3">
            <a class="btn-arena is-muted" href="<?= $this->Url->build('/lobby') ?>">Back to lobby</a>
        </p>
    </div>
</div>
