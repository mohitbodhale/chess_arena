<?php
/**
 * The arena rules.
 *
 * @var \App\View\AppView $this
 */

$this->assign('title', 'Arena rules');
?>
<div class="shell" style="padding:2.5rem 0 3.5rem;max-width:900px;">
    <span class="eyebrow">How the arena works</span>
    <h1 style="font-size:2.1rem;margin:.4rem 0 1.2rem;">Rules of the arena</h1>

    <div class="surface surface-pad mb-3">
        <h2 style="font-size:1.15rem;margin:0 0 .6rem;">Taking a seat</h2>
        <p class="muted" style="margin:0;">
            Every contest has a published entry fee and a fixed number of seats. The fee is
            taken from your deposit balance the moment you enter and it is refunded in full
            when you leave before the contest starts. A contest is locked for good once the
            first game is played.
        </p>
    </div>

    <div class="surface surface-pad mb-3">
        <h2 style="font-size:1.15rem;margin:0 0 .6rem;">Scoring</h2>
        <p class="muted" style="margin:0;">
            Swiss and round-robin league tournaments award 1 point for a win, 0.5 for a draw
            and 0 for a loss. League ties use Sonneborn–Berger, then Buchholz; Swiss ties use
            match time, time bonus, wins, rating and registration order. Older single-round
            contests keep the scoring rules shown on their contest page.
        </p>
    </div>

    <div class="surface surface-pad mb-3">
        <h2 style="font-size:1.15rem;margin:0 0 .6rem;">Round-robin league and playoffs</h2>
        <p class="muted" style="margin:0;">
            Every entrant plays every other entrant once. Odd-sized fields receive a recorded
            half-point bye. After the league, the top four advance to semifinals: first seed
            plays fourth and second plays third. The semifinal winners play for the title,
            while the semifinal losers play for third. Fields with fewer than four entrants
            finish by league standings. Drawn playoff games continue through decisive tiebreaks.
        </p>
    </div>

    <div class="surface surface-pad mb-3">
        <h2 style="font-size:1.15rem;margin:0 0 .6rem;">Swiss rounds</h2>
        <p class="muted" style="margin:0;">
            The number of rounds is calculated from the registered field when the contest
            starts: at least one round, using the ceiling of log₂ of the field.
            Each round pairs players with similar scores and avoids repeat opponents where
            possible. An odd-sized field gets a recorded 1-point bye, and the next round starts
            automatically after every game in the current round is complete. The final
            standings determine first, second, and third place; the top three share the prizes.
        </p>
    </div>

    <div class="surface surface-pad mb-3">
        <h2 style="font-size:1.15rem;margin:0 0 .6rem;">Elimination brackets</h2>
        <p class="muted" style="margin:0;">
            In single elimination, win to advance and a loss ends your run. The bracket size and
            number of rounds are based on the players who actually enter. When the field is not
            a power of two, the highest-rated seeds receive first-round byes. A drawn game is
            replayed as a decisive tiebreak until one player advances. The semifinal losers play
            a third-place playoff alongside the championship final. For a three-player field,
            the first-round loser takes third. Prizes go to the champion, runner-up, and third
            place.
        </p>
    </div>

    <div class="surface surface-pad mb-3">
        <h2 style="font-size:1.15rem;margin:0 0 .6rem;">The prize money</h2>
        <p class="muted" style="margin:0;">
            The contest page shows the organizer's commission and payout split before you
            enter. The remaining collected entry fees form the prize pool and are shared by the
            top three finishers (or fewer when the tournament has fewer than three entrants).
        </p>
    </div>

    <div class="surface surface-pad mb-3">
        <h2 style="font-size:1.15rem;margin:0 0 .6rem;">Clocks and conduct</h2>
        <p class="muted" style="margin:0;">
            Every game runs on the time control of its format. A player who runs out of time
            loses on time, and a game can be ended by resigning or by agreeing a draw. Abuse of
            the clock or of other players costs you your seat in the arena.
        </p>
    </div>

    <a class="btn-arena" href="<?= $this->Url->build('/lobby') ?>">
        <i class="fa fa-bolt"></i> Find a contest
    </a>
</div>
