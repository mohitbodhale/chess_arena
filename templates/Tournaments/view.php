<?php
/**
 * The detail page of a single contest.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Tournament $tournament
 * @var array<\App\Model\Entity\TournamentRegistration> $registrations
 * @var array<int, \App\Model\Entity\TournamentRegistration> $standings
 * @var array<int, array<string, mixed>> $prizeRows
 * @var array<string, mixed> $roundProgress
 * @var array<string, mixed> $roundTree
 * @var array<\App\Model\Entity\TournamentBye> $roundByes
 * @var array<\App\Model\Entity\ArenaMatch> $matches
 * @var array<int, bool> $matchViewIds
 * @var bool $isRegistered
 * @var bool $canJoin
 * @var bool $canManage
 */

$this->assign('title', (string)$tournament->get('title'));
$status = (string)$tournament->get('status');
$percent = (int)$tournament->get('slots_filled_percent');
$isSwiss = $tournament->get('tournament_format') === 'swiss';
$isElimination = $tournament->get('tournament_format') === 'elimination';
$isLeaguePlayoffs = $tournament->get('tournament_format') === 'league_playoffs';
$hasPlayoffs = $isElimination || $isLeaguePlayoffs;
$leagueRounds = (int)$roundProgress['total_rounds'] - ((int)$tournament->get('filled_slots') >= 4 ? 2 : 0);
$defaultRules = match ((string)$tournament->get('tournament_format')) {
    'swiss' => 'Swiss format. Win = 1 point, draw = 0.5 points, loss = 0 points. Rounds are paired by score; players avoid repeat opponents where possible, and an odd field receives a 1-point bye.',
    'elimination' => 'Single-elimination format. Win the match to advance. Higher-rated seeds receive first-round byes when the bracket is not full. A drawn game is followed by decisive tiebreak games. The semifinal losers play a third-place playoff alongside the championship final.',
    'league_playoffs' => 'Round-robin league. Every player meets every other player once; a player receives 0.5 points for an odd-field bye. A win is 1 point and a draw is 0.5. Tied scores use Sonneborn–Berger then Buchholz. With four or more players, the top four advance to semifinals; semifinal losers play for third place alongside the championship final.',
    default => 'Single-round format. Win = 3 points, draw = 1 point, loss = 0 points, plus up to 2 time bonus points for every game.',
};
?>
<style>
    .round-tree-columns::before {
        content: "";
        display: block;
        height: 0;
    }
    .round-tree-column > .pill {
        margin-bottom: .25rem;
    }
    .round-tree-column > .surface + .surface {
        border-left: 2px dashed var(--line);
    }
    .round-tree .surface {
        transition: border-color .15s ease, opacity .15s ease;
    }
</style>
<div class="lobby-hero">
    <div class="shell">
        <div class="d-flex flex-wrap justify-content-between align-items-start">
            <div>
                <span class="eyebrow"><?= h((string)$tournament->get('category')) ?> · <?= h((string)$tournament->get('time_control')) ?></span>
                <h1><?= h((string)$tournament->get('title')) ?></h1>
                <p>
                    Hosted by <strong><?= h((string)($tournament->get('organizer')['username'] ?? 'Chess Arena')) ?></strong>
                    · starts <span data-countdown="<?= h((string)$tournament->get('start_time')) ?>">—</span>
                </p>
                <?php if ($isSwiss) : ?>
                    <p class="tiny muted">
                        Swiss tournament · <?= $status === 'Upcoming'
                            ? 'round count is set from the registered field when it starts'
                            : (int)$roundProgress['total_rounds'] . ' rounds' ?>
                        <?php if ($status === 'Live' && $roundProgress['current_round'] > 0) : ?>
                            · Round <?= (int)$roundProgress['current_round'] ?> of <?= (int)$roundProgress['total_rounds'] ?>
                        <?php endif; ?>
                    </p>
                <?php elseif ($isElimination) : ?>
                    <p class="tiny muted">
                        Single elimination · <?= $status === 'Upcoming'
                            ? 'bracket rounds and byes are set from the registered field when it starts'
                            : (int)$roundProgress['total_rounds'] . ' rounds' ?>
                        <?php if ($status === 'Live' && $roundProgress['current_round'] > 0) : ?>
                            · Round <?= (int)$roundProgress['current_round'] ?> of <?= (int)$roundProgress['total_rounds'] ?>
                        <?php endif; ?>
                    </p>
                <?php elseif ($isLeaguePlayoffs) : ?>
                    <p class="tiny muted">
                        Round-robin league + playoffs · <?= $status === 'Upcoming'
                            ? 'every player meets every other player once'
                            : (int)$roundProgress['total_rounds'] . ' total rounds' ?>
                        <?php if ($status === 'Live' && $roundProgress['current_round'] > 0) : ?>
                            · Round <?= (int)$roundProgress['current_round'] ?> of <?= (int)$roundProgress['total_rounds'] ?>
                        <?php endif; ?>
                    </p>
                <?php elseif ($status === 'Live') : ?>
                    <p class="tiny muted">
                        Single-round format · Round <?= max(1, (int)$roundProgress['current_round']) ?>
                    </p>
                <?php endif; ?>
                <?php if ($roundByes !== []) : ?>
                    <p class="tiny muted">
                        <?= $isElimination ? 'Bracket byes:' : 'Byes:' ?>
                        <?php foreach ($roundByes as $index => $bye) : ?>
                            <?= $index > 0 ? ' · ' : '' ?>
                            Round <?= (int)$bye->get('round_number') ?> —
                            <?= h((string)($bye->get('user')['username'] ?? 'Player')) ?>
                            <?= $isElimination ? 'advanced with a bye' : '(+' . number_format((float)$bye->get('points_awarded'), 1) . ')' ?>
                        <?php endforeach; ?>
                    </p>
                <?php endif; ?>
                <?php if ($hasPlayoffs && $status !== 'Upcoming') : ?>
                    <div class="surface surface-pad mt-3">
                        <h3 style="margin:0 0 .75rem;font-size:1.05rem;">
                            <?= $isLeaguePlayoffs ? 'League and playoff progress' : 'Knockout bracket progress' ?>
                        </h3>
                        <div class="d-flex flex-wrap" style="gap:.5rem;">
                            <?php foreach ($roundProgress['rounds'] as $roundNumber => $round) : ?>
                                <?php
                                $roundLabel = $isLeaguePlayoffs
                                    ? match (true) {
                                        (int)$roundNumber <= $leagueRounds => 'League round ' . (int)$roundNumber,
                                        (int)$roundNumber === $leagueRounds + 1 => 'Semifinals',
                                        default => 'Final + 3rd place',
                                    }
                                    : match (true) {
                                        (int)$roundNumber === (int)$roundProgress['total_rounds']
                                            && (int)$tournament->get('filled_slots') >= 4 => 'Final + 3rd place',
                                        (int)$roundNumber === (int)$roundProgress['total_rounds'] => 'Championship final',
                                        (int)$tournament->get('filled_slots') >= 4
                                            && (int)$roundNumber === (int)$roundProgress['total_rounds'] - 1 => 'Semifinals',
                                        default => 'Round ' . (int)$roundNumber,
                                    };
                                ?>
                                <span class="pill <?= $round['complete'] ? 'is-done' : 'is-open' ?>">
                                    <?= h($roundLabel) ?> · <?= (int)$round['completed'] ?>/<?= (int)$round['matches'] ?> games
                                    <?php if ((int)$round['byes'] > 0) : ?>
                                        · <?= (int)$round['byes'] ?> <?= (int)$round['byes'] === 1 ? 'bye' : 'byes' ?>
                                    <?php endif; ?>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
            <div class="d-flex align-items-center mt-3 mt-md-0">
                <span class="pill <?= $status === 'Live' ? 'is-live' : ($status === 'Completed' ? 'is-done' : 'is-open') ?> mr-2">
                    <?php if ($status === 'Live') : ?>
                        <span class="dot-pulse"></span>Live
                    <?php else : ?>
                        <?= h($status) ?>
                    <?php endif; ?>
                </span>
                <a class="btn-arena is-muted" href="<?= $this->Url->build('/lobby') ?>">
                    <i class="fa fa-arrow-left"></i> Back to lobby
                </a>
            </div>
        </div>
    </div>
</div>

<div class="shell">
    <div class="section" style="padding-top:1.8rem;">
        <div class="tournament-detail-layout" style="display:grid;grid-template-columns:1.4fr .9fr;gap:1.5rem;align-items:start;">

            <div>
                <div class="surface surface-pad">
                    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
                        <div>
                            <span class="section-label">Prize pool</span>
                            <div style="font-family:var(--display);font-size:2.4rem;line-height:1;color:var(--accent);">
                                ₹<?= number_format((float)$tournament->get('prize_pool')) ?>
                            </div>
                        </div>
                        <div class="text-right">
                            <span class="section-label">Entry fee</span>
                            <div style="font-family:var(--mono);font-size:1.4rem;color:var(--text);">
                                ₹<?= number_format((float)$tournament->get('entry_fee')) ?>
                            </div>
                        </div>
                    </div>

                    <div class="slot-head">
                        <span><b><?= (int)$tournament->get('filled_slots') ?></b> of <?= (int)$tournament->get('max_slots') ?> seats filled</span>
                        <span><?= (int)$tournament->get('slots_remaining') ?> left</span>
                    </div>
                    <div class="slot-bar <?= $tournament->get('is_full') ? 'is-full' : '' ?>">
                        <span style="width:<?= $percent ?>%"></span>
                    </div>

                    <div class="d-flex flex-wrap align-items-center mt-4" style="gap:.7rem;">
                        <?php if ($isRegistered) : ?>
                            <span class="pill is-open">You are registered</span>
                            <?php if ($myMatch !== null && $myMatch->get('status') === 'Live') : ?>
                                <a class="btn-arena"
                                   href="<?= $this->Url->build(['controller' => 'Matches', 'action' => 'play', $myMatch->get('id')]) ?>">
                                    <i class="fa fa-circle-play"></i> Play now
                                </a>
                            <?php elseif ($myMatch !== null) : ?>
                                <a class="btn-arena is-ghost"
                                   href="<?= $this->Url->build(['controller' => 'Matches', 'action' => 'play', $myMatch->get('id')]) ?>">
                                    <?= $myMatch->get('status') === 'Pending' ? 'Scheduled match' : 'Your board' ?>
                                </a>
                            <?php endif; ?>
                            <?php if ($myMatch !== null && $myMatch->get('status') === 'Pending' && $myMatch->get('scheduled_at') !== null) : ?>
                                <span class="tiny muted">
                                    <?= h(date('M j, Y g:i A', strtotime((string)$myMatch->get('scheduled_at')))) ?>
                                </span>
                            <?php endif; ?>
                            <?php if ($status === 'Upcoming') : ?>
                                <?= $this->Form->postLink(
                                    'Leave contest',
                                    ['controller' => 'Tournaments', 'action' => 'leave', $tournament->get('id')],
                                    ['class' => 'btn-arena is-muted', 'confirm' => 'Leave this contest and get a refund?'],
                                ) ?>
                            <?php endif; ?>
                        <?php elseif ($canJoin) : ?>
                            <?= $this->Form->postLink(
                                'Join for ₹' . number_format((float)$tournament->get('entry_fee')),
                                ['controller' => 'Tournaments', 'action' => 'join', $tournament->get('id')],
                                ['class' => 'btn-arena'],
                            ) ?>
                        <?php else : ?>
                            <span class="pill is-done">
                                <?= $tournament->get('is_full') ? 'All seats sold' : 'Entries closed' ?>
                            </span>
                        <?php endif; ?>

                        <?php if ($canManage) : ?>
                            <a class="btn-arena is-ghost" href="<?= $this->Url->build(['controller' => 'Admin', 'action' => 'slots', $tournament->get('id')]) ?>">
                                Manage slots
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="surface surface-pad mt-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
                        <div>
                            <h3 style="margin:0;font-size:1.15rem;">Matches &amp; pairings</h3>
                            <p class="tiny muted mb-0">
                                <?= $isElimination
                                    ? 'Rounds advance automatically when every game is decided. The semifinals lead to a championship final and a third-place playoff.'
                                    : 'Open a board to follow or play your match.' ?>
                            </p>
                        </div>
                    </div>
                    <?php if ($matches === []) : ?>
                        <p class="muted">
                            <?= $status === 'Upcoming'
                                ? 'Pairings will appear here after the contest starts.'
                                : 'No matches have been generated yet.' ?>
                        </p>
                    <?php else : ?>
                        <div style="overflow-x:auto;">
                            <table class="table" style="margin:0;color:var(--text);">
                                <thead>
                                <tr>
                                    <th style="width:100px;">Round</th>
                                    <th>White</th>
                                    <th>Black</th>
                                    <th style="width:110px;">Status</th>
                                    <th style="width:110px;">Result</th>
                                    <th style="width:140px;"></th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($matches as $match) : ?>
                                    <tr>
                                        <td class="mono tiny">
                                            <?php if ($hasPlayoffs && (bool)$match->get('is_third_place')) : ?>
                                                Third-place playoff
                                            <?php elseif ($isLeaguePlayoffs && (int)$match->get('round_number') <= $leagueRounds) : ?>
                                                League · Round <?= (int)$match->get('round_number') ?>
                                            <?php elseif ($isLeaguePlayoffs && (int)$match->get('round_number') === $leagueRounds + 1) : ?>
                                                Semifinal
                                            <?php elseif ($hasPlayoffs && (int)$match->get('round_number') === (int)$roundProgress['total_rounds']) : ?>
                                                Championship final
                                            <?php elseif ($isElimination && (int)$tournament->get('filled_slots') >= 4 && (int)$match->get('round_number') === (int)$roundProgress['total_rounds'] - 1) : ?>
                                                Semifinal
                                            <?php else : ?>
                                                Round <?= (int)$match->get('round_number') ?>
                                            <?php endif; ?>
                                            <?= (bool)$match->get('is_tiebreak') ? ' · Tiebreak' : '' ?>
                                        </td>
                                        <td><?= h((string)($match->get('white_player')['username'] ?? '—')) ?></td>
                                        <td><?= h((string)($match->get('black_player')['username'] ?? '—')) ?></td>
                                        <td>
                                            <span class="pill <?= $match->get('status') === 'Live'
                                                ? 'is-live'
                                                : ($match->get('status') === 'Completed' ? 'is-done' : 'is-open') ?>">
                                                <?= h($match->get('status') === 'Pending' ? 'Scheduled' : (string)$match->get('status')) ?>
                                            </span>
                                            <?php if ($match->get('status') === 'Pending' && $match->get('scheduled_at') !== null) : ?>
                                                <div class="tiny muted">
                                                    <?= h(date('M j, Y g:i A', strtotime((string)$match->get('scheduled_at')))) ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="mono tiny"><?= h((string)($match->get('result') ?? '—')) ?></td>
                                        <td class="text-right">
                                            <?php if (isset($matchViewIds[(int)$match->get('id')])) : ?>
                                                <a class="btn-arena is-ghost"
                                                   href="<?= $this->Url->build(['controller' => 'Matches', 'action' => 'play', $match->get('id')]) ?>">
                                                    Open board
                                                </a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($roundTree !== []) : ?>
                    <div class="surface surface-pad mt-3">
                        <div class="d-flex flex-wrap justify-content-between align-items-center mb-2">
                            <div>
                                <h3 style="margin:0;font-size:1.15rem;">
                                    <?= $roundTree['is_elimination'] ? 'Bracket tree' : 'League & playoff tree' ?>
                                </h3>
                                <p class="tiny muted mb-0">
                                    <?= $roundTree['is_elimination']
                                        ? 'Each round feeds the next: a match is marked with the two earlier matches whose winners advance into it.'
                                        : 'League games are grouped by round; the top four advance to the semifinals, then the final and third-place playoff.' ?>
                                </p>
                            </div>
                            <span class="pill is-open">
                                <?= (int)$roundTree['total_rounds'] ?> rounds
                                <?= $roundTree['is_league'] ? '· ' . (int)$roundTree['league_rounds'] . ' league' : '' ?>
                            </span>
                        </div>

                        <div class="round-tree" style="overflow-x:auto;padding-top:.75rem;">
                            <?php if ($roundTree['is_elimination']) : ?>
                                <?php
                                // Single-elimination bracket: one column per round,
                                // match cards linked by their feeding matches.
                                $roundsByNumber = [];
                                foreach ($roundTree['rounds'] as $roundData) {
                                    $roundsByNumber[$roundData['round']] = $roundData;
                                }
                                ?>
                                <div class="bracket-graph" style="display:flex;gap:2rem;min-width:max-content;align-items:flex-start;padding:1rem 0.25rem;">
                                    <?php foreach ($roundTree['rounds'] as $roundData) :
                                        $roundNumber = $roundData['round'];
                                        $label = $roundTree['round_labels'][$roundNumber] ?? ('Round ' . $roundNumber);
                                        $isFinalRound = $roundNumber === (int)$roundTree['total_rounds'];
                                    ?>
                                        <div class="bracket-column" style="display:flex;flex-direction:column;gap:1.5rem;min-width:250px;flex:0 0 auto;">
                                            <div class="pill <?= $isFinalRound ? 'is-done' : 'is-open' ?>" style="align-self:center;">
                                                <?= h($label) ?>
                                            </div>
                                            <?php foreach ($roundData['matches'] as $match) :
                                                $winnerId = null;
                                                if ($match['result'] === 'White_Win') { $winnerId = $match['white']['id']; }
                                                elseif ($match['result'] === 'Black_Win') { $winnerId = $match['black']['id']; }
                                                $tag = $match['is_third_place'] ? '3rd place' : ($match['is_tiebreak'] ? 'Tiebreak' : null);
                                            ?>
                                                <div class="bracket-card surface surface-pad"
                                                     style="flex:0 0 auto;border-radius:12px;border:1px solid var(--line);background:var(--bg-elev-2);min-width:230px;position:relative;">
                                                    <div class="tiny muted mb-1" style="display:flex;justify-content:space-between;">
                                                        <span>#<?= (int)$match['id'] ?></span>
                                                        <span>
                                                            <?php if ($match['status'] === 'Completed') : ?>
                                                                <span class="pill is-done"><?= h($tag ?? $match['result']) ?></span>
                                                            <?php else : ?>
                                                                <span class="pill is-open">Live</span>
                                                            <?php endif; ?>
                                                        </span>
                                                    </div>
                                                    <div style="font-size:.9rem;line-height:1.55;">
                                                        <div style="<?= $match['white']['id'] === $winnerId ? 'font-weight:700;' : '' ?>opacity:<?= $winnerId !== null && $match['white']['id'] !== $winnerId ? '.5' : '1' ?>;">
                                                            <?= $match['white']['id'] === $winnerId ? '<i class="fa fa-trophy" style="font-size:.7rem;"></i> ' : '' ?><?= h($match['white']['username']) ?>
                                                        </div>
                                                        <div style="<?= $match['black']['id'] === $winnerId ? 'font-weight:700;' : '' ?>opacity:<?= $winnerId !== null && $match['black']['id'] !== $winnerId ? '.5' : '1' ?>;">
                                                            <?= $match['black']['id'] === $winnerId ? '<i class="fa fa-trophy" style="font-size:.7rem;"></i> ' : '' ?><?= h($match['black']['username']) ?>
                                                        </div>
                                                    </div>
                                                    <?php if (!empty($match['feeds'])) : ?>
                                                        <div class="bracket-connector" style="position:absolute;left:100%;top:50%;width:2rem;border-top:2px solid var(--accent-line);"></div>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endforeach; ?>
                                            <?php foreach ($roundData['byes'] as $bye) : ?>
                                                <div class="bracket-card bye-card surface surface-pad"
                                                     style="flex:0 0 auto;border-radius:12px;border:1px dashed var(--accent-line);background:var(--accent-soft);min-width:230px;font-size:.85rem;color:var(--accent);">
                                                    <i class="fa fa-hourglass-half"></i> BYE — <?= h($bye['username']) ?>
                                                    <span class="mono tiny" style="float:right;">+<?= number_format($bye['points_awarded'], 1) ?></span>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else : ?>
                                <?php
                                // League + playoffs: league rounds as rows (each a graph
                                // of matches with BYE chips), then the playoff bracket.
                                $leagueRounds = (int)$roundTree['league_rounds'];
                                $playoffRounds = array_values(array_filter(
                                    $roundTree['rounds'],
                                    static fn(array $r): bool => $r['round'] > $leagueRounds,
                                ));
                                ?>
                                <div class="league-graph">
                                    <div class="pill is-open mb-2">League rounds · every player meets every other once (odd fields get a BYE each round)</div>
                                    <?php foreach ($roundTree['rounds'] as $roundData) :
                                        if ($roundData['round'] > $leagueRounds) { continue; }
                                        $label = $roundTree['round_labels'][$roundData['round']] ?? ('League round ' . $roundData['round']);
                                    ?>
                                        <div class="league-round-surface surface surface-pad mb-2"
                                             style="border-radius:12px;border:1px solid var(--line);background:var(--bg-elev-2);">
                                            <div class="tiny muted mb-1"><?= h($label) ?></div>
                                            <div style="display:flex;flex-wrap:wrap;gap:.5rem;">
                                                <?php foreach ($roundData['matches'] as $match) :
                                                    $winnerId = null;
                                                    if ($match['result'] === 'White_Win') { $winnerId = $match['white']['id']; }
                                                    elseif ($match['result'] === 'Black_Win') { $winnerId = $match['black']['id']; }
                                                ?>
                                                    <div class="league-match mono tiny"
                                                         style="padding:.4rem .7rem;border-radius:8px;border:1px solid var(--line);background:var(--bg-elev);color:var(--text-dim);">
                                                        <?= h($match['white']['username']) ?> vs <?= h($match['black']['username']) ?>
                                                        <?php if ($match['status'] === 'Completed') : ?>
                                                            <span style="color:var(--accent);">→ <?= h($winnerId !== null ? ($match['white']['id'] === $winnerId ? $match['white']['username'] : $match['black']['username']) : '?') ?></span>
                                                        <?php else : ?>
                                                            <span style="color:var(--warn);">Live</span>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endforeach; ?>
                                                <?php foreach ($roundData['byes'] as $bye) : ?>
                                                    <div class="league-bye mono tiny"
                                                         style="padding:.4rem .7rem;border-radius:8px;border:1px dashed var(--accent-line);background:var(--accent-soft);color:var(--accent);">
                                                        <i class="fa fa-hourglass-half"></i> BYE <?= h($bye['username']) ?> (+<?= number_format($bye['points_awarded'], 1) ?>)
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>

                                    <?php if ($playoffRounds !== []) : ?>
                                        <div class="pill is-done mb-2 mt-3">Playoffs · top four advance</div>
                                        <div class="bracket-graph" style="display:flex;gap:2rem;min-width:max-content;align-items:flex-start;padding:.5rem 0.25rem;">
                                            <?php foreach ($playoffRounds as $roundData) :
                                                $label = $roundTree['round_labels'][$roundData['round']] ?? ('Round ' . $roundData['round']);
                                            ?>
                                                <div class="bracket-column" style="display:flex;flex-direction:column;gap:1rem;min-width:240px;flex:0 0 auto;">
                                                    <div class="pill is-open"><?= h($label) ?></div>
                                                    <?php foreach ($roundData['matches'] as $match) :
                                                        $winnerId = null;
                                                        if ($match['result'] === 'White_Win') { $winnerId = $match['white']['id']; }
                                                        elseif ($match['result'] === 'Black_Win') { $winnerId = $match['black']['id']; }
                                                        $tag = $match['is_third_place'] ? '3rd place' : null;
                                                    ?>
                                                        <div class="bracket-card surface surface-pad"
                                                             style="flex:0 0 auto;border-radius:12px;border:1px solid var(--line);background:var(--bg-elev-2);min-width:230px;">
                                                            <div class="tiny muted mb-1" style="display:flex;justify-content:space-between;">
                                                                <span>#<?= (int)$match['id'] ?></span>
                                                                <span>
                                                                    <?php if ($match['status'] === 'Completed') : ?>
                                                                        <span class="pill is-done"><?= h($tag ?? $match['result']) ?></span>
                                                                    <?php else : ?>
                                                                        <span class="pill is-open">Live</span>
                                                                    <?php endif; ?>
                                                                </span>
                                                            </div>
                                                            <div style="font-size:.9rem;line-height:1.55;">
                                                                <div style="<?= $match['white']['id'] === $winnerId ? 'font-weight:700;' : '' ?>opacity:<?= $winnerId !== null && $match['white']['id'] !== $winnerId ? '.5' : '1' ?>;">
                                                                    <?= $match['white']['id'] === $winnerId ? '<i class="fa fa-trophy" style="font-size:.7rem;"></i> ' : '' ?><?= h($match['white']['username']) ?>
                                                                </div>
                                                                <div style="<?= $match['black']['id'] === $winnerId ? 'font-weight:700;' : '' ?>opacity:<?= $winnerId !== null && $match['black']['id'] !== $winnerId ? '.5' : '1' ?>;">
                                                                    <?= $match['black']['id'] === $winnerId ? '<i class="fa fa-trophy" style="font-size:.7rem;"></i> ' : '' ?><?= h($match['black']['username']) ?>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="surface surface-pad mt-3">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h3 style="margin:0;font-size:1.15rem;">Standings</h3>
                        <a class="tiny" href="<?= $this->Url->build(['controller' => 'Leaderboard', 'action' => 'tournament', $tournament->get('id')]) ?>">
                            Full leaderboard
                        </a>
                    </div>

                    <?php if ($standings === []) : ?>
                        <p class="muted">No players have joined this contest yet.</p>
                    <?php else : ?>
                        <div style="overflow-x:auto;">
                            <table class="table" style="margin:0;color:var(--text);">
                                <thead>
                                <tr>
                                    <th style="width:56px;">Rank</th>
                                    <th>Player</th>
                                    <th style="width:70px;">Rating</th>
                                    <th style="width:90px;">W / D / L</th>
                                    <th style="width:90px;">Bonus</th>
                                    <th style="width:90px;">Points</th>
                                    <th style="width:80px;">Time</th>
                                    <th style="width:130px;">Tie-break basis</th>
                                    <th style="width:110px;">Prize</th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($standings as $rank => $registration) : ?>
                                    <?php $regUserId = (int)($registration->get('user_id') ?? 0); ?>
                                    <tr>
                                        <td>
                                            <span class="rank-cell <?= $rank <= 3 ? 'is-' . $rank : '' ?>"><?= $rank ?></span>
                                        </td>
                                        <td><?= h((string)($registration->get('user')['username'] ?? 'Player')) ?></td>
                                        <td class="mono tiny"><?= (int)($registration->get('user')['rating'] ?? 0) ?></td>
                                        <td class="mono tiny">
                                            <?= (int)$registration->get('wins') ?> / <?= (int)$registration->get('draws') ?> / <?= (int)$registration->get('losses') ?>
                                        </td>
                                        <td class="mono tiny"><?= number_format((float)$registration->get('time_bonus'), 1) ?></td>
                                        <td class="points"><?= number_format((float)$registration->get('score'), 1) ?></td>
                                        <td class="mono tiny muted"><?= h($matchDurations[$regUserId] ?? '—') ?></td>
                                        <td class="mono tiny muted">
                                            <?= h((string)($tieBreakBasis[$rank] ?? '-')) ?>
                                        </td>
                                        <td class="mono tiny">
                                            <?= (float)$registration->get('prize_won') > 0 ? '₹' . number_format((float)$registration->get('prize_won')) : '—' ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <p class="tiny muted mt-2">
                            <?= $isLeaguePlayoffs
                                ? 'Tie-break order when league points are level:'
                                : 'Tie-break order when points are level:' ?>
                            <strong><?= $isLeaguePlayoffs
                                ? 'points → Sonneborn–Berger → Buchholz → match time → time bonus → wins → rating → registration order'
                                : 'points → match time → time bonus → wins → rating → registration order' ?></strong>.
                            The "Tie-break basis" column shows which criterion separated each player from the one above.
                        </p>
                    <?php endif; ?>
                </div>
            </div>

            <div>
                <div class="surface surface-pad">
                    <h3 style="margin:0 0 .9rem;font-size:1.05rem;">Prize breakdown</h3>
                    <?php if ($prizeRows === []) : ?>
                        <p class="muted tiny">The organizer has not published a payout ladder yet.</p>
                    <?php else : ?>
                        <?php foreach ($prizeRows as $row) : ?>
                            <div class="prize-row mb-2">
                                <span class="rank"><i><?= (int)$row['rank'] ?></i> <?= h((string)$row['label']) ?></span>
                                <span class="amount">₹<?= number_format((float)$row['amount']) ?></span>
                            </div>
                        <?php endforeach; ?>
                        <hr style="margin:.9rem 0;">
                        <div class="prize-row">
                            <span class="rank">Total distributed</span>
                            <span class="amount">
                                ₹<?= number_format(array_sum(array_column($prizeRows, 'amount'))) ?>
                            </span>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="surface surface-pad mt-3">
                    <h3 style="margin:0 0 .9rem;font-size:1.05rem;">Rules</h3>
                    <p class="muted tiny" style="white-space:pre-line;">
                        <?= h((string)($tournament->get('rules') ?: $defaultRules)) ?>
                    </p>
                </div>

                <div class="surface surface-pad mt-3">
                    <h3 style="margin:0 0 .9rem;font-size:1.05rem;">Registered players</h3>
                    <?php if ($registrations === []) : ?>
                        <p class="muted tiny">Nobody has entered yet.</p>
                    <?php else : ?>
                        <?php foreach ($registrations as $registration) : ?>
                            <div class="d-flex align-items-center mb-2">
                                <span class="avatar" style="width:30px;height:30px;border-radius:8px;display:grid;place-items:center;background:var(--bg-elev-2);border:1px solid var(--line);font-size:.72rem;">
                                    <?= h(strtoupper(substr((string)($registration->get('user')['username'] ?? 'P'), 0, 2))) ?>
                                </span>
                                <span class="ml-2" style="font-size:.88rem;">
                                    <?= h((string)($registration->get('user')['username'] ?? 'Player')) ?>
                                </span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
