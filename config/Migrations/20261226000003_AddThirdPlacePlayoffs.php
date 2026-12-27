<?php
declare(strict_types=1);

use Cake\Cache\Cache;
use Migrations\BaseMigration;

/**
 * Marks the third-place playoff in elimination brackets.
 */
class AddThirdPlacePlayoffs extends BaseMigration
{
    /**
     * Add playoff match metadata.
     *
     * @return void
     */
    public function up(): void
    {
        $this->table('matches')
            ->addColumn('is_third_place', 'boolean', ['default' => false, 'null' => false])
            ->update();

        $this->clearSchemaCache();
    }

    /**
     * Remove playoff match metadata.
     *
     * @return void
     */
    public function down(): void
    {
        $this->table('matches')
            ->removeColumn('is_third_place')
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
