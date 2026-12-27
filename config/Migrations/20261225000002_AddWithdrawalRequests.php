<?php
declare(strict_types=1);

use Cake\Cache\Cache;
use Migrations\BaseMigration;

/**
 * Stores player withdrawal requests and the reserved funds behind them.
 */
class AddWithdrawalRequests extends BaseMigration
{
    public function up(): void
    {
        $this->table('withdrawal_requests')
            ->addColumn('user_id', 'integer', [
                'null' => false,
            ])
            ->addColumn('amount', 'decimal', [
                'precision' => 10,
                'scale' => 2,
                'null' => false,
            ])
            ->addColumn('deposit_amount', 'decimal', [
                'precision' => 10,
                'scale' => 2,
                'default' => 0,
                'null' => false,
            ])
            ->addColumn('winnings_amount', 'decimal', [
                'precision' => 10,
                'scale' => 2,
                'default' => 0,
                'null' => false,
            ])
            ->addColumn('payout_method', 'string', [
                'limit' => 20,
                'null' => false,
            ])
            ->addColumn('upi_id', 'string', [
                'limit' => 100,
                'null' => true,
            ])
            ->addColumn('account_holder', 'string', [
                'limit' => 100,
                'null' => true,
            ])
            ->addColumn('account_number', 'string', [
                'limit' => 50,
                'null' => true,
            ])
            ->addColumn('ifsc_code', 'string', [
                'limit' => 20,
                'null' => true,
            ])
            ->addColumn('payout_reference', 'string', [
                'limit' => 100,
                'null' => true,
            ])
            ->addColumn('status', 'string', [
                'limit' => 20,
                'default' => 'pending',
                'null' => false,
            ])
            ->addColumn('processed_by', 'integer', [
                'null' => true,
            ])
            ->addColumn('processed_at', 'datetime', [
                'null' => true,
            ])
            ->addColumn('created_at', 'datetime', [
                'null' => false,
                'default' => 'CURRENT_TIMESTAMP',
            ])
            ->addForeignKey('user_id', 'users', 'id', [
                'delete' => 'CASCADE',
                'update' => 'CASCADE',
            ])
            ->addForeignKey('processed_by', 'users', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'CASCADE',
            ])
            ->addIndex(['user_id'])
            ->addIndex(['status'])
            ->create();

        $this->clearSchemaCache();
    }

    public function down(): void
    {
        $this->dropTable('withdrawal_requests');
        $this->clearSchemaCache();
    }

    protected function clearSchemaCache(): void
    {
        if (Cache::getConfig('default')) {
            Cache::clear('default');
        }
        if (Cache::getConfig('_cake_model_')) {
            Cache::clear('_cake_model_');
        }
    }
}
