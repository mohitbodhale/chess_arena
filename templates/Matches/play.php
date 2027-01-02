<?php
/**
 * The live arena: board, clocks, evaluation bar and move history.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\ArenaMatch $match
 * @var array<string, mixed> $state
 * @var bool $isWhite
 * @var bool $canPlay
 */

use App\Service\Tournament\MatchService;

$this->assign('title', 'Live match');
$whiteName = (string)($match->get('white_player')['username'] ?? 'White');
$blackName = (string)($match->get('black_player')['username'] ?? 'Black');
$whitePicture = (string)($match->get('white_player')['profile_picture'] ?? '');
$blackPicture = (string)($match->get('black_player')['profile_picture'] ?? '');
$matchId = (int)$match->get('id');
$isOver = ($state['status'] ?? 'Live') !== 'Live';
$tournament = $match->get('tournament');
$tournamentFormat = (string)($tournament['tournament_format'] ?? '');
$isLeaguePlayoffs = $tournamentFormat === 'league_playoffs';
$leagueRounds = (int)($tournament['total_rounds'] ?? 0) - ((int)($tournament['filled_slots'] ?? 0) >= 4 ? 2 : 0);
$isLeagueStage = $isLeaguePlayoffs && (int)$match->get('round_number') <= $leagueRounds;
$isKnockout = $tournamentFormat === 'elimination' || ($isLeaguePlayoffs && !$isLeagueStage);
$isChessScoring = $tournamentFormat === 'swiss' || $isLeagueStage;
?>
<div class="shell" style="padding-top:1.8rem;padding-bottom:2.5rem;">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
        <div>
            <span class="eyebrow">
                <?= $tournamentFormat === 'elimination'
                    ? 'Elimination'
                    : ($isLeaguePlayoffs ? ($isLeagueStage ? 'League' : 'League playoff') : 'Live match') ?>
                #<?= $matchId ?>
                <?php if ((bool)$match->get('is_third_place')) : ?>
                    · Third-place playoff
                <?php elseif ($isKnockout && (int)$match->get('round_number') === (int)($tournament['total_rounds'] ?? 0)) : ?>
                    · Championship final
                <?php elseif ($isLeaguePlayoffs && $isKnockout) : ?>
                    · Semifinal
                <?php endif; ?>
                <?= (bool)$match->get('is_tiebreak') ? ' · Tiebreak' : '' ?>
            </span>
            <h1 style="font-size:1.5rem;margin:.3rem 0 0;">
                <?= h((string)($match->get('tournament')['title'] ?? 'Tournament')) ?>
            </h1>
        </div>
        <a class="btn-arena is-muted" href="<?= $this->Url->build('/lobby') ?>">
            <i class="fa fa-arrow-left"></i> Lobby
        </a>
    </div>

    <div class="arena-grid">
        <div>
            <div class="surface surface-pad">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <div class="d-flex align-items-center player-card" data-card="b">
                        <span class="avatar mr-2" style="width:34px;height:34px;border-radius:9px;display:grid;place-items:center;background:var(--bg-elev-2);border:1px solid var(--line);font-size:.72rem;">
                            <?php if ($blackPicture !== '') : ?>
                                <img src="<?= h($this->Url->build('/uploads/profile-pictures/' . rawurlencode($blackPicture))) ?>"
                                     alt="<?= h($blackName) ?>" style="width:100%;height:100%;object-fit:cover;border-radius:inherit;">
                            <?php else : ?>
                                <?= h(strtoupper(substr($blackName, 0, 2))) ?>
                            <?php endif; ?>
                        </span>
                        <div>
                            <div style="font-weight:600;font-size:.95rem;" data-player="b"><?= h($blackName) ?></div>
                            <div class="tiny muted">Black · rating <?= (int)($match->get('black_player')['rating'] ?? 0) ?></div>
                        </div>
                    </div>
                    <div class="clock" data-clock="b"><?= $this->Number->format((int)($state['black_time_ms'] ?? 0) / 1000, ['precision' => 0]) ?></div>
                </div>

                <div class="board-wrap">
                    <div class="eval-bar" title="Evaluation">
                        <span id="arena-eval-fill" style="height:50%"></span>
                        <i id="arena-eval-label">0.0</i>
                    </div>
                    <div class="board" id="arena-board"></div>
                </div>

                <div class="d-flex justify-content-between align-items-center mt-3">
                    <div class="d-flex align-items-center player-card" data-card="w">
                        <span class="avatar mr-2" style="width:34px;height:34px;border-radius:9px;display:grid;place-items:center;background:var(--bg-elev-2);border:1px solid var(--line);font-size:.72rem;">
                            <?php if ($whitePicture !== '') : ?>
                                <img src="<?= h($this->Url->build('/uploads/profile-pictures/' . rawurlencode($whitePicture))) ?>"
                                     alt="<?= h($whiteName) ?>" style="width:100%;height:100%;object-fit:cover;border-radius:inherit;">
                            <?php else : ?>
                                <?= h(strtoupper(substr($whiteName, 0, 2))) ?>
                            <?php endif; ?>
                        </span>
                        <div>
                            <div style="font-weight:600;font-size:.95rem;" data-player="w"><?= h($whiteName) ?></div>
                            <div class="tiny muted">White · rating <?= (int)($match->get('white_player')['rating'] ?? 0) ?></div>
                        </div>
                    </div>
                    <div class="clock" data-clock="w"><?= $this->Number->format((int)($state['white_time_ms'] ?? 0) / 1000, ['precision' => 0]) ?></div>
                    <?php if ($canPlay) : ?>
                        <button type="button" class="btn-arena is-ghost btn-sm" id="arena-reconnect" style="margin-left:.5rem;">
                            <i class="fa fa-refresh"></i> Reconnect
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="game-banner mt-3" id="arena-banner"></div>
        </div>

        <div>
            <div class="surface surface-pad">
                <div class="d-flex justify-content-between align-items-center">
                    <h3 style="margin:0;font-size:1.05rem;">Game state</h3>
                    <span class="pill <?= $isOver ? 'is-done' : 'is-live' ?>" id="arena-status-pill">
                        <?= $isOver ? 'Finished' : 'Live' ?>
                    </span>
                </div>

                <div class="move-list" id="arena-moves"></div>

                <p class="tiny muted" id="arena-status" style="margin:.6rem 0 0;"></p>

                <?php if ($canPlay) : ?>
                    <div class="d-flex mt-3" style="gap:.6rem;">
                        <button type="button" class="btn-arena is-muted" id="arena-draw" style="flex:1;">
                            <i class="fa fa-handshake"></i> Draw
                        </button>
                        <button type="button" class="btn-arena is-danger" id="arena-resign" style="flex:1;">
                            <i class="fa fa-flag"></i> Resign
                        </button>
                    </div>
                <?php endif; ?>
            </div>

            <div class="surface surface-pad mt-3">
                <h3 style="margin:0 0 .8rem;font-size:1.05rem;">Scoring</h3>
                <?php if ($isKnockout) : ?>
                    <p class="tiny muted" style="margin:0;">
                        Win to advance. A draw starts another decisive tiebreak game; a first-round bye
                        advances its player automatically.
                    </p>
                <?php elseif ($isChessScoring) : ?>
                    <table class="scoring-table" style="font-size:.85rem;">
                        <tr>
                            <td>Win</td>
                            <td><strong>+1</strong></td>
                        </tr>
                        <tr>
                            <td>Draw</td>
                            <td><strong>+0.5</strong></td>
                        </tr>
                        <tr>
                            <td>Loss</td>
                            <td><strong>0</strong></td>
                        </tr>
                        <tr>
                            <td>Time bonus</td>
                            <td>tie-break only</td>
                        </tr>
                    </table>
                <?php else : ?>
                <table class="scoring-table" style="font-size:.85rem;">
                    <tr>
                        <td>Win</td>
                        <td><strong>+3</strong></td>
                    </tr>
                    <tr>
                        <td>Draw</td>
                        <td><strong>+1</strong></td>
                    </tr>
                    <tr>
                        <td>Loss</td>
                        <td><strong>0</strong></td>
                    </tr>
                    <tr>
                        <td>Time bonus</td>
                        <td>up to <strong>+2</strong></td>
                    </tr>
                </table>
                <p class="tiny muted" style="margin:.7rem 0 0;">
                    Every second left on the clock when the game ends is converted into bonus
                    points, no matter the result.
                </p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="promotion-overlay" id="promotion-overlay">
    <div class="promotion-card">
        <strong>Promote to</strong>
        <div class="promotion-options">
            <button type="button" data-promotion="q">♕</button>
            <button type="button" data-promotion="r">♖</button>
            <button type="button" data-promotion="b">♗</button>
            <button type="button" data-promotion="n">♘</button>
        </div>
    </div>
</div>

<div class="clock-warn" id="arena-clock-warn">
    <span class="dot"></span>
    <span>Time is running out!</span>
</div>

<div class="match-end-modal" id="arena-match-end-modal">
    <div class="match-end-card">
        <div class="modal-head">
            <div class="modal-badge" id="arena-end-badge"></div>
            <h2><span id="arena-end-title">Match over</span></h2>
        </div>
        <div class="match-meta">
            <div class="side" id="arena-side-white">
                <div class="avatar" id="arena-end-white-avatar"></div>
                <div class="name" id="arena-end-white-name">White</div>
                <div class="rating" id="arena-end-white-rating">—</div>
            </div>
            <div class="vs">vs</div>
            <div class="side" id="arena-side-black">
                <div class="avatar" id="arena-end-black-avatar"></div>
                <div class="name" id="arena-end-black-name">Black</div>
                <div class="rating" id="arena-end-black-rating">—</div>
            </div>
        </div>
        <div class="result-strip">
            <div class="result-pill" id="arena-end-white-pill">
                <span style="font-size:.7rem;color:var(--text-mute);text-transform:uppercase;letter-spacing:.1em;">White</span>
                <b id="arena-end-white-score">—</b>
            </div>
            <div class="result-pill" id="arena-end-draw-pill" style="display:none;">
                <span style="font-size:.7rem;color:var(--text-mute);text-transform:uppercase;letter-spacing:.1em;">Draw</span>
                <b id="arena-end-draw-score">—</b>
            </div>
            <div class="result-pill" id="arena-end-black-pill">
                <span style="font-size:.7rem;color:var(--text-mute);text-transform:uppercase;letter-spacing:.1em;">Black</span>
                <b id="arena-end-black-score">—</b>
            </div>
        </div>
        <div class="detail-row">
            <span>Result</span>
            <span id="arena-end-result-text" style="color:var(--text);font-weight:700;">—</span>
        </div>
        <div class="detail-row">
            <span>Duration</span>
            <span id="arena-end-duration">—</span>
        </div>
        <div class="detail-row">
            <span>Termination</span>
            <span id="arena-end-termination">—</span>
        </div>
        <div class="modal-actions">
            <button type="button" class="btn-arena is-muted" id="arena-end-rematch">Rematch</button>
            <button type="button" class="btn-arena is-muted" id="arena-end-lobby">Lobby</button>
        </div>
    </div>
</div>

<?php $this->start('script'); ?>
<script>
    window.ARENA_BOARD = {
        state: <?= json_encode($state, JSON_THROW_ON_ERROR) ?>,
        flipped: <?= $isWhite ? 'false' : 'true' ?>,
        readOnly: <?= $canPlay ? 'false' : 'true' ?>,
        moveUrl: <?= json_encode($this->Url->build(['controller' => 'Matches', 'action' => 'move', $matchId]), JSON_THROW_ON_ERROR) ?>,
        stateUrl: <?= json_encode($this->Url->build(['controller' => 'Matches', 'action' => 'state', $matchId]), JSON_THROW_ON_ERROR) ?>,
        reconnectUrl: <?= json_encode($this->Url->build(['controller' => 'Matches', 'action' => 'reconnect', $matchId]), JSON_THROW_ON_ERROR) ?>,
        resignUrl: <?= json_encode($this->Url->build(['controller' => 'Matches', 'action' => 'resign', $matchId]), JSON_THROW_ON_ERROR) ?>,
        drawUrl: <?= json_encode($this->Url->build(['controller' => 'Matches', 'action' => 'draw', $matchId]), JSON_THROW_ON_ERROR) ?>,
        whiteWins: <?= $isWhite ? 'true' : 'false' ?>,
        blackWins: <?= $isWhite ? 'false' : 'true' ?>,
        whiteName: <?= json_encode($whiteName) ?>,
        blackName: <?= json_encode($blackName) ?>,
        whiteRating: <?= (int)($match->get('white_player')['rating'] ?? 0) ?>,
        blackRating: <?= (int)($match->get('black_player')['rating'] ?? 0) ?>
    };
</script>
<?= $this->Html->script('chess.bundle.js') ?>
<?= $this->Html->script('arena.js') ?>
<?php $this->end(); ?>
