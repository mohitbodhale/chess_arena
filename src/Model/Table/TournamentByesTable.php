<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * Swiss-round byes awarded to players in odd-sized fields.
 */
class TournamentByesTable extends Table
{
    /**
     * Configure the byes table and its owning associations.
     *
     * @param array<string, mixed> $config Table configuration.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('tournament_byes');
        $this->setPrimaryKey('id');

        $this->belongsTo('Users', [
            'foreignKey' => 'user_id',
            'joinType' => 'INNER',
        ]);
        $this->belongsTo('Tournaments', [
            'foreignKey' => 'tournament_id',
            'joinType' => 'INNER',
        ]);
    }

    /**
     * Validate stored byes and optional bracket position.
     *
     * @param \Cake\Validation\Validator $validator Validator instance.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->integer('tournament_id')
            ->notEmptyString('tournament_id');
        $validator
            ->integer('user_id')
            ->notEmptyString('user_id');
        $validator
            ->integer('round_number')
            ->greaterThanOrEqual('round_number', 1)
            ->notEmptyString('round_number');
        $validator
            ->decimal('points_awarded')
            ->greaterThanOrEqual('points_awarded', 0)
            ->notEmptyString('points_awarded');
        $validator
            ->integer('bracket_position')
            ->greaterThanOrEqual('bracket_position', 1)
            ->allowEmptyString('bracket_position');

        return $validator;
    }
}
