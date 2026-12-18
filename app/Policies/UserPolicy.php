<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Policies;

use App\Models\CompanyUser;
use App\Models\User;

/**
 * Class UserPolicy.
 */
class UserPolicy extends EntityPolicy
{
    /**
     *  Checks if the user has create permissions.
     *
     * @param  User $user
     * @return bool
     */
    public function create(User $user): bool
    {
        return $user->isAdmin() || $user->hasPermission('create_user') || $user->hasPermission('create_all');
    }

    /*
    *
    * We need to override as User does not have the company_id property!!!!!
    *
    * We use the CompanyUser table as a proxy
    */
    public function edit(User $user, $user_entity): bool
    {
        $company_user = CompanyUser::whereUserId($user_entity->id)->AuthCompany()->exists();

        return $user->isAdmin() && $company_user && ($user->account_id === $user_entity->account_id);
    }

    /**
     * As edit(), but a user deleted from the acting company still has a soft deleted
     * membership there, and restoring them from that company has to be allowed.
     */
    public function restore(User $user, $user_entity): bool
    {
        $company_user = CompanyUser::withTrashed()->whereUserId($user_entity->id)->AuthCompany()->exists();

        return $user->isAdmin() && $company_user && ($user->account_id === $user_entity->account_id);
    }
}
