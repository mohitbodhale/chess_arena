<?php
declare(strict_types=1);

use Cake\Cache\Cache;
use Migrations\BaseMigration;

/**
 * Lets admins enable or disable the wallet bonus for new registrations.
 */
class AddSignupBonusSetting extends BaseMigration
{
    public function up(): void
    {
        $this->table('payment_settings')
            ->addColumn('signup_bonus_enabled', 'boolean', [
                'default' => true,
                'null' => false,
            ])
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
        $this->table('payment_settings')
            ->removeColumn('signup_bonus_enabled')
            ->update();

        if (Cache::getConfig('default')) {
            Cache::clear('default');
        }
        if (Cache::getConfig('_cake_model_')) {
            Cache::clear('_cake_model_');
        }
    }
}
