<?php
declare(strict_types=1);

use Cake\Cache\Cache;
use Migrations\BaseMigration;

/**
 * Stores the admin-managed deposit QR and each user's payment reference.
 */
class AddDepositPaymentQrAndUtr extends BaseMigration
{
    public function up(): void
    {
        $this->table('payment_settings')
            ->addColumn('qr_image_path', 'string', [
                'limit' => 255,
                'null' => true,
            ])
            ->create();

        $this->execute('INSERT INTO `payment_settings` (`id`, `qr_image_path`) VALUES (1, NULL)');

        $this->table('deposit_requests')
            ->addColumn('utr_number', 'string', [
                'limit' => 100,
                'null' => true,
                'comment' => 'UPI transaction reference submitted by the player.',
            ])
            ->addIndex(['utr_number'], ['unique' => true])
            ->update();

        if (Cache::getConfig('default')) {
            Cache::clear('default');
        }
        if (Cache::getConfig('_cake_model_')) {
            Cache::clear('_cake_model_');
        }
    }

    public function down(): void
    {
        $this->table('deposit_requests')
            ->removeIndex(['utr_number'])
            ->removeColumn('utr_number')
            ->update();
        $this->dropTable('payment_settings');

        if (Cache::getConfig('default')) {
            Cache::clear('default');
        }
        if (Cache::getConfig('_cake_model_')) {
            Cache::clear('_cake_model_');
        }
    }
}
