<?php
declare(strict_types=1);

use Cake\Cache\Cache;
use Migrations\BaseMigration;

/**
 * Adds seeded elimination bracket positions and chess tiebreak match metadata.
 */
class AddEliminationBrackets extends BaseMigration
{
    /**
     * Add elimination tournament persistence.
     *
     * @return void
     */
    public function up(): void
    {
        $this->table('matches')
            ->addColumn('bracket_position', 'integer', ['null' => true])
            ->addColumn('is_tiebreak', 'boolean', ['default' => false, 'null' => false])
            ->addColumn('tiebreak_for_match_id', 'integer', ['null' => true])
            ->addIndex(['tournament_id', 'round_number', 'bracket_position'])
            ->addIndex(['tiebreak_for_match_id'])
            ->update();

        $this->table('tournament_byes')
            ->removeIndex(['tournament_id', 'round_number'])
            ->addColumn('bracket_position', 'integer', ['null' => true])
            ->addIndex(['tournament_id', 'round_number'])
            ->update();

        $this->table('tournaments')
            ->changeColumn('tournament_format', 'string', [
                'default' => 'swiss',
                'limit' => 20,
                'null' => false,
            ])
            ->update();

        $this->clearSchemaCache();
    }

    /**
     * Remove elimination tournament persistence.
     *
     * @return void
     */
    public function down(): void
    {
        $this->execute(
            "DELETE b FROM `tournament_byes` b "
            . "INNER JOIN `tournaments` t ON t.`id` = b.`tournament_id` "
            . "WHERE t.`tournament_format` = 'elimination'",
        );

        $this->table('tournament_byes')
            ->removeIndex(['tournament_id', 'round_number'])
            ->removeColumn('bracket_position')
            ->addIndex(['tournament_id', 'round_number'], ['unique' => true])
            ->update();

        $this->table('matches')
            ->removeIndex(['tournament_id', 'round_number', 'bracket_position'])
            ->removeIndex(['tiebreak_for_match_id'])
            ->removeColumn('bracket_position')
            ->removeColumn('is_tiebreak')
            ->removeColumn('tiebreak_for_match_id')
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
