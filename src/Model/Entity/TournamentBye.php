<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

/**
 * A round bye awarded to a player in league, Swiss, or elimination tournaments.
 *
 * @property int $id
 * @property int $tournament_id
 * @property int $user_id
 * @property int $round_number
 * @property float $points_awarded
 * @property int|null $bracket_position
 * @property \Cake\I18n\DateTime $created_at
 *
 * @property \App\Model\Entity\User $user
 */
class TournamentBye extends Entity
{
    /**
     * Fields that can be mass assigned.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'tournament_id' => true,
        'user_id' => true,
        'round_number' => true,
        'points_awarded' => true,
        'bracket_position' => true,
        'created_at' => true,
        'user' => true,
    ];
}
