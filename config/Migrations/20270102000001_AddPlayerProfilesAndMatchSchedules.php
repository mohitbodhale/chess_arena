<?php
declare(strict_types=1);

use Cake\Cache\Cache;
use Migrations\BaseMigration;

/**
 * Stores optional player contact/profile details and scheduled match slots.
 */
class AddPlayerProfilesAndMatchSchedules extends BaseMigration
{
    /**
     * Add optional profile fields and match appointment times.
     *
     * @return void
     */
    public function up(): void
    {
        $this->table('users')
            ->addColumn('mobile', 'string', ['limit' => 30, 'null' => true])
            ->addColumn('profile_picture', 'string', ['limit' => 255, 'null' => true])
            ->update();

        $this->table('matches')
            ->addColumn('scheduled_at', 'datetime', ['null' => true])
            ->update();

        $this->clearSchemaCache();
    }

    /**
     * Remove the profile fields and schedule column.
     *
     * @return void
     */
    public function down(): void
    {
        $this->table('users')
            ->removeColumn('mobile')
            ->removeColumn('profile_picture')
            ->update();

        $this->table('matches')
            ->removeColumn('scheduled_at')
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
