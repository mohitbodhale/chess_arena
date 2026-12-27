<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

/**
 * Withdrawal request for a player's reserved wallet funds.
 *
 * @property int $id
 * @property int $user_id
 * @property string $amount
 * @property string $deposit_amount
 * @property string $winnings_amount
 * @property string $payout_method
 * @property string|null $upi_id
 * @property string|null $account_holder
 * @property string|null $account_number
 * @property string|null $ifsc_code
 * @property string|null $payout_reference
 * @property string $status
 * @property int|null $processed_by
 * @property \Cake\I18n\DateTime|null $processed_at
 * @property \Cake\I18n\DateTime $created_at
 */
class WithdrawalRequest extends Entity
{
    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'user_id' => true,
        'amount' => true,
        'deposit_amount' => true,
        'winnings_amount' => true,
        'payout_method' => true,
        'upi_id' => true,
        'account_holder' => true,
        'account_number' => true,
        'ifsc_code' => true,
        'payout_reference' => true,
        'status' => true,
        'processed_by' => true,
        'processed_at' => true,
        'created_at' => true,
    ];

    public function isPending(): bool
    {
        return $this->get('status') === 'pending';
    }

    public function isPaid(): bool
    {
        return $this->get('status') === 'paid';
    }

    public function isRejected(): bool
    {
        return $this->get('status') === 'rejected';
    }
}
