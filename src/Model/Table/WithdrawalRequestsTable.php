<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * WithdrawalRequests Model
 *
 * @method \App\Model\Entity\WithdrawalRequest newEmptyEntity()
 * @method \App\Model\Entity\WithdrawalRequest newEntity(array $data, array $options = [])
 * @method \App\Model\Entity\WithdrawalRequest get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \App\Model\Entity\WithdrawalRequest|false save(\Cake\Datasource\EntityInterface $entity, array $options = [])
 */
class WithdrawalRequestsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('withdrawal_requests');
        $this->setDisplayField('id');
        $this->setPrimaryKey('id');

        $this->belongsTo('Users', [
            'foreignKey' => 'user_id',
            'joinType' => 'INNER',
        ]);
    }

    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->integer('user_id')
            ->notEmptyString('user_id');

        $validator
            ->decimal('amount')
            ->greaterThan('amount', 0)
            ->notEmptyString('amount');

        $validator
            ->decimal('deposit_amount')
            ->greaterThanOrEqual('deposit_amount', 0)
            ->notEmptyString('deposit_amount');

        $validator
            ->decimal('winnings_amount')
            ->greaterThanOrEqual('winnings_amount', 0)
            ->notEmptyString('winnings_amount');

        $validator
            ->scalar('payout_method')
            ->inList('payout_method', ['upi', 'bank'])
            ->notEmptyString('payout_method');

        foreach (['upi_id', 'account_holder', 'account_number', 'ifsc_code', 'payout_reference'] as $field) {
            $validator->scalar($field)->allowEmptyString($field);
        }

        $validator
            ->scalar('status')
            ->inList('status', ['pending', 'paid', 'rejected'])
            ->notEmptyString('status');

        $validator
            ->integer('processed_by')
            ->allowEmptyString('processed_by');

        $validator
            ->dateTime('processed_at')
            ->allowEmptyDateTime('processed_at');

        $validator
            ->dateTime('created_at')
            ->notEmptyDateTime('created_at');

        return $validator;
    }

    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->existsIn(['user_id'], 'Users'), ['errorField' => 'user_id']);

        return $rules;
    }
}
