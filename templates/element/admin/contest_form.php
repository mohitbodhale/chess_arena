<?php
/**
 * The tournament creator form, shared by the admin and the organizer.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Tournament $tournament
 * @var string $formAction
 * @var array<\App\Model\Entity\User> $organizers
 * @var bool $showPlatformFee
 */

use App\Service\Tournament\TimeControl;

$categoryOptions = [];
foreach (TimeControl::CATEGORIES as $key => $meta) {
    $categoryOptions[$key] = $meta['label'] . ' · ' . $meta['display'];
}

$organizerOptions = [];
foreach (($organizers ?? []) as $organizer) {
    $organizerOptions[(int)$organizer->get('id')] = (string)$organizer->get('username')
        . ' (' . (string)($organizer->get('role')['name'] ?? 'Player') . ')';
}

$organizerValue = $tournament->get('organizer_id');
if ($organizerValue === null && $organizerOptions !== []) {
    $organizerValue = array_key_first($organizerOptions);
}

$startValue = $tournament->get('start_time');
if ($startValue instanceof \Cake\I18n\DateTime) {
    $startValue = $startValue->format('Y-m-d\TH:i');
} elseif ($startValue === null) {
    $startValue = date('Y-m-d\TH:i', strtotime('+1 hour'));
}
?>
<div class="card">
    <div class="card-header">
        <h3 class="card-title">Contest configuration</h3>
    </div>
    <div class="card-body">
        <?= $this->Form->create($tournament, ['url' => $formAction]) ?>
        <?php $errors = $tournament->getErrors(); ?>
        <?php if ($errors !== [] && $errors !== null) : ?>
            <div class="error" style="margin:0 0 1rem;padding:.75rem 1rem;background:var(--bg-elev-1);border:1px solid var(--danger);border-radius:6px;color:var(--danger);font-size:.85rem;">
                <strong>Please fix the following:</strong>
                <ul style="margin:.4rem 0 0;padding-left:1.2rem;">
                    <?php foreach ($errors as $field => $messages) : ?>
                        <?php foreach ((array)$messages as $message) : ?>
                            <li><?= h((string)$field) ?>: <?= h((string)$message) ?></li>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
        <div class="row">
            <div class="col-md-7">
                <div class="field">
                    <?= $this->Form->label('title', 'Contest title') ?>
                    <?= $this->Form->text('title', [
                        'class' => 'form-control',
                        'placeholder' => 'Friday Night Blitz Championship',
                        'required' => true,
                    ]) ?>
                    <?php $titleErrors = $tournament->getErrors(); ?>
                    <?php if (isset($titleErrors['title'])) : ?>
                        <div class="error"><?= h((string)$titleErrors['title'][0]) ?></div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-md-5">
                <div class="field">
                    <?= $this->Form->label('category', 'Format') ?>
                    <?= $this->Form->select('category', $categoryOptions, ['class' => 'form-control']) ?>
                    <div class="help">
                        The clock follows the format:
                        <?= implode(', ', array_map(
                            fn ($meta) => $meta['label'] . ' ' . $meta['display'],
                            TimeControl::CATEGORIES,
                        )) ?>.
                    </div>
                </div>
            </div>
        </div>

        <div class="field">
            <?= $this->Form->label('tournament_format', 'Tournament structure') ?>
            <?= $this->Form->select('tournament_format', [
                'league_playoffs' => 'Round-robin league + playoffs',
                'swiss' => 'Swiss rounds',
                'elimination' => 'Single elimination',
            ], [
                'class' => 'form-control',
                'value' => $tournament->get('tournament_format') ?? 'league_playoffs',
            ]) ?>
            <div class="help">
                The league plays every opponent once, awards standard chess points, and ranks tied
                players by Sonneborn–Berger then Buchholz. With four or more players, the top four
                advance to seeded semifinals; finalists play for first and second, and semifinal
                losers play for third. Swiss and single-elimination formats are also available.
                The top three places receive prizes when at least three players enter.
            </div>
        </div>

        <div class="row">
            <div class="col-md-3 col-6">
                <div class="field">
                    <?= $this->Form->label('entry_fee', 'Entry fee (₹)') ?>
                    <?= $this->Form->text('entry_fee', ['class' => 'form-control', 'required' => true]) ?>
                </div>
            </div>
            <div class="col-md-3 col-6">
                <div class="field">
                    <?= $this->Form->label('max_slots', 'Total seats') ?>
                    <?= $this->Form->text('max_slots', ['class' => 'form-control', 'required' => true]) ?>
                </div>
            </div>
            <div class="col-md-3 col-6">
                <div class="field">
                    <?= $this->Form->label('prize_pool', 'Prize pool (₹)') ?>
                    <?= $this->Form->text('prize_pool', [
                        'class' => 'form-control',
                        'placeholder' => 'Auto: 90% of the collected fees',
                    ]) ?>
                </div>
            </div>
            <div class="col-md-3 col-6">
                <div class="field">
                    <?= $this->Form->label('start_time', 'Start time') ?>
                    <?= $this->Form->text('start_time', [
                        'class' => 'form-control',
                        'type' => 'datetime-local',
                        'value' => $startValue,
                        'required' => true,
                    ]) ?>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-md-5">
                <div class="field">
                    <label>&nbsp;</label>
                    <button type="submit" class="btn-arena" style="width:100%;">
                        <i class="fa fa-check"></i> Save contest
                    </button>
                </div>
            </div>
            <?php if ($organizerOptions !== []) : ?>
                <div class="col-md-4">
                    <div class="field">
                        <?= $this->Form->label('organizer_id', 'Organizer') ?>
                        <?= $this->Form->select('organizer_id', $organizerOptions, [
                            'class' => 'form-control',
                            'value' => $organizerValue,
                        ]) ?>
                    </div>
                </div>
                    </div>
                </div>
            <?php endif; ?>
            <?php if (!empty($showPlatformFee)) : ?>
            <div class="col-md-4">
                <div class="field">
                    <?= $this->Form->label('platform_fee', 'Platform fee (%)') ?>
                    <?= $this->Form->text('platform_fee', [
                        'class' => 'form-control',
                        'value' => $tournament->get('platform_fee') ?? '10.00',
                        'required' => true,
                    ]) ?>
                    <div class="help">
                        The share of the collected entry fees the arena keeps. The rest is
                        the prize pool for the winners.
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="field">
                    <label>Prize places</label>
                    <div class="form-control" aria-readonly="true">Top 3 players</div>
                    <div class="help">
                        The top three finishers receive prizes. League playoffs and
                        elimination tournaments use a third-place playoff.
                    </div>
                </div>
            </div>
            <?php endif; ?>
            <div class="col-md-3">
                <div class="field">
                    <label>&nbsp;</label>
                    <button type="submit" class="btn-arena" style="width:100%;">
                        <i class="fa fa-check"></i> Save contest
                    </button>
                </div>
            </div>
        </div>

        <div class="field">
            <?= $this->Form->label('rules', 'Rules shown to the players') ?>
            <?= $this->Form->textarea('rules', [
                'class' => 'form-control',
                'rows' => 4,
                'placeholder' => "League: every player meets every other player once. Win = 1 point, draw = 0.5 points, loss = 0 points; an odd-field bye is 0.5 points. Top four play semifinals, then a championship final and third-place playoff.\nSwiss: win = 1 point, draw = 0.5 points, loss = 0 points. Pairings use scores and odd fields receive a 1-point bye.\nSingle elimination: winners advance in a seeded bracket. Highest seeds receive byes if needed; drawn games require a decisive tiebreak.\nA player may enter a contest only once.",
            ]) ?>
        </div>
        <?= $this->Form->end() ?>
    </div>
</div>
