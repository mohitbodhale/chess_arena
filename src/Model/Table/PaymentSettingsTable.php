<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * Stores the admin-configured payment QR used for wallet deposits.
 */
class PaymentSettingsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('payment_settings');
        $this->setPrimaryKey('id');
    }
}
