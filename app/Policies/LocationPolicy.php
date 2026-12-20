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

use App\Models\User;

/**
 * Class ClientPolicy.
 */
class LocationPolicy extends EntityPolicy
{
    /**
     *  Checks if the user has create permissions.
     *
     * @param  User $user
     * @return bool
     */
    public function create(User $user): bool
    {
        return $user->hasIntersectPermissionsOrAdmin([
            'create_client',
            'create_vendor',
            'edit_client',
            'edit_vendor',
        ]);
        // return $user->isAdmin() || $user->hasPermission('create_vendor') || $user->hasPermission('create_client') || $user->hasPermission('create_all');
    }

    public function edit(User $user, $entity): bool
    {
        if ($entity->company_id != $user->companyId()) {
            return false;
        }

        return parent::edit($user, $entity)
            || ($entity->client_id && !$entity->vendor_id && $user->hasPermission('edit_client'))
            || ($entity->vendor_id && !$entity->client_id && $user->hasPermission('edit_vendor'));
    }
}
