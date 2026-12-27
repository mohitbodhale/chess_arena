<?php
declare(strict_types=1);

use Cake\Cache\Cache;
use Migrations\BaseMigration;

/**
 * Adds Swiss tournament configuration and records round byes.
 */
class AddSwissTournamentRounds extends BaseMigration
{
    /**
     * Apply Swiss tournament fields and create the bye ledger.
     *
     * @return void
     */
    public function up(): void
    {
        $this->table('tournaments')
            ->addColumn('tournament_format', 'string', [
                'default' => 'swiss',
                'limit' => 20,
                'null' => false,
            ])
            ->addColumn('total_rounds', 'integer', [
                'default' => 5,
                'null' => false,
            ])
            ->update();

        $this->execute(
            "UPDATE `tournaments` SET `tournament_format` = 'single_round', `total_rounds` = 1 "
            . "WHERE `status` IN ('Live', 'Completed')",
        );

        $this->table('tournament_byes')
            ->addColumn('tournament_id', 'integer', ['null' => false])
            ->addColumn('user_id', 'integer', ['null' => false])
            ->addColumn('round_number', 'integer', ['null' => false])
            ->addColumn('points_awarded', 'decimal', [
                'precision' => 3,
                'scale' => 1,
                'default' => 1.0,
                'null' => false,
            ])
            ->addColumn('created_at', 'datetime', [
                'default' => 'CURRENT_TIMESTAMP',
                'null' => false,
            ])
            ->addForeignKey('tournament_id', 'tournaments', 'id', [
                'delete' => 'CASCADE',
                'update' => 'CASCADE',
            ])
            ->addForeignKey('user_id', 'users', 'id', [
                'delete' => 'CASCADE',
                'update' => 'CASCADE',
            ])
            ->addIndex(['tournament_id', 'round_number'], ['unique' => true])
            ->addIndex(['tournament_id', 'user_id'])
            ->create();

        $this->clearSchemaCache();
    }

    /**
     * Remove the Swiss fields and bye ledger.
     *
     * @return void
     */
    public function down(): void
    {
        $this->dropTable('tournament_byes');
        $this->table('tournaments')
            ->removeColumn('total_rounds')
            ->removeColumn('tournament_format')
            ->update();

        $this->clearSchemaCache();
    }

    /**
     * Clear CakePHP schema caches after the migration.
     *
     * @return void
     */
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
