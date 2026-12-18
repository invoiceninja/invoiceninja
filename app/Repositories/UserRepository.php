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

namespace App\Repositories;

use App\Models\Task;
use App\Models\User;
use App\Utils\Ninja;
use App\Models\Quote;
use App\Models\Client;
use App\Models\Credit;
use App\Models\Vendor;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Project;
use App\Models\CompanyUser;
use App\Models\CompanyToken;
use Illuminate\Http\Request;
use App\Models\PurchaseOrder;
use App\Models\RecurringQuote;
use App\Utils\Traits\MakesHash;
use App\Models\RecurringExpense;
use App\Models\RecurringInvoice;
use App\Events\User\UserWasPurged;
use Illuminate\Support\Facades\DB;
use App\DataMapper\CompanySettings;
use App\Events\User\UserWasDeleted;
use App\Events\User\UserWasArchived;
use App\Events\User\UserWasRestored;
use App\Repositories\BaseRepository;
use Illuminate\Support\Facades\Hash;
use App\Jobs\Company\CreateCompanyToken;
use App\Http\Controllers\Traits\VerifiesUserEmail;

/**
 * UserRepository.
 */
class UserRepository extends BaseRepository
{
    use MakesHash;
    use VerifiesUserEmail;

    /**
     * Saves the user and its contacts.
     *
     * @param array $data The data
     * @param \App\Models\User $user The user
     * @return \App\Models\User The updated user object
     */
    public function save(array $data, User $user, $unset_company_user = false, $is_migrating = false)
    {
        // A user's assistant consent is theirs to give (AssistantController):
        // attach() writes every pivot key it is handed, $fillable or not, so
        // another user can never record it for them here.
        if (isset($data['company_user']) && is_array($data['company_user'])) {
            unset($data['company_user']['assistant_consent']);
        }

        $details = $data;

        /*
         * Getting: SQLSTATE[42S22]: Column not found: 1054 Unknown column 'company_user'
         * because of User::unguard().
         * Solution. Unset company_user per request.
         */

        if ($unset_company_user) {
            unset($details['company_user']);
        }

        $company = auth()->user()->company();
        $account = $company->account;

        if (request()->has('validated_phone')) {
            $details['phone'] = request()->input('validated_phone');
            $user->verified_phone_number = false;
        }

        $user->fill($details);

        //allow users to change only their passwords - not others!
        if (auth()->user()->id == $user->id && array_key_exists('password', $data) && isset($data['password'])) {
            $user->password = Hash::make($data['password']);
        }

        //@18-10-2024 - ensure no cross account linkage.
        if (is_numeric($user->account_id) && $user->account_id != $account->id) {
            throw new \Illuminate\Auth\Access\AuthorizationException("Illegal operation encountered for {$user->hashed_id}", 401);
        }

        $user->account_id = $account->id; //We should never change the account_id if it is set at this point.

        if (strlen($user->password ?? '') >= 1) {
            $user->has_password = true;
        }

        $user->save();

        if (isset($data['company_user'])) {
            $cu = CompanyUser::query()->whereUserId($user->id)->whereCompanyId($company->id)->withTrashed()->first();
            $data['company_user']['account_id'] = $user->account_id;

            /*No company user exists - attach the user*/
            if (! $cu) {    
                $data['company_user']['notifications'] = isset($data['company_user']['notifications']['email']) ? $data['company_user']['notifications'] : CompanySettings::notificationDefaults();
                $data['company_user']['is_owner'] = false;
                $user->companies()->attach($company->id, $data['company_user']);
            } else {
                if (auth()->user()->isOwner()) {
                    $cu->fill($data['company_user']);
                    $this->restoreCompanyUser($cu);
                    $cu->save();

                    //05-08-2022
                    if ($cu->tokens()->count() == 0) {
                        (new CreateCompanyToken($cu->company, $cu->user, 'restored_user'))->handle();
                    }
                } elseif (auth()->user()->isAdmin()) {
                    unset($data['company_user']['is_owner']);
                    $cu->fill($data['company_user']);
                    $this->restoreCompanyUser($cu);
                    $cu->save();

                    //05-08-2022
                    if ($cu->tokens()->count() == 0) {
                        (new CreateCompanyToken($cu->company, $cu->user, 'restored_user'))->handle();
                    }
                } else {
                    $cu->notifications = $data['company_user']['notifications'] ?? '';
                    $cu->settings = $data['company_user']['settings'] ?? '';
                    $cu->save();
                }
            }

            $user->with(['company_users' => function ($query) use ($company, $user) {
                $query->whereCompanyId($company->id)
                      ->whereUserId($user->id);
            }])->first();
        }
        $user->restore();

        $this->verifyCorrectCompanySizeForPermissions($user);

        return $user->fresh();
    }

    public function destroy(array $data, User $user)
    {
        if ($user->hasOwnerFlag()) {
            return $user;
        }

        if (array_key_exists('company_user', $data)) {

            $company = auth()->user()->company();

            $cu = CompanyUser::query()->whereUserId($user->id)
                             ->whereCompanyId($company->id)
                             ->first();

            $cu->tokens()->forceDelete();
            $cu->forceDelete();
        }

        event(new UserWasDeleted($user, auth()->user(), auth()->user()->company(), Ninja::eventVars(auth()->user() ? auth()->user()->id : null)));

        $user->delete();

        return $user->fresh();
    }

    /*
     * Soft deletes the user and the company user
     */
    public function delete($user)
    {
        $company = auth()->user()->company();

        $cu = CompanyUser::query()->whereUserId($user->id)
                         ->whereCompanyId($company->id)
                         ->first();

        if ($cu) {
            $cu->delete();

            /* Delete revokes the user's keys in every company. They share the membership's deleted_at, so a restore can tell them from keys revoked on their own. */
            $cu->tokens()->update(['deleted_at' => $this->rawDeletedAt($cu)]);
        }

        event(new UserWasDeleted($user, auth()->user(), $company, Ninja::eventVars(auth()->user() ? auth()->user()->id : null)));

        $user->is_deleted = true;
        $user->save();
        $user->delete();

        return $user->fresh();
    }

    public function archive($user)
    {
        if ($user->trashed()) {
            return;
        }

        $user->delete();

        event(new UserWasArchived($user, auth()->user(), auth()->user()->company, Ninja::eventVars(auth()->user() ? auth()->user()->id : null)));
    }

    /**
     * @param $user
     */
    public function restore($user)
    {
        if (! $user->trashed()) {
            return;
        }

        if (Ninja::isHosted()) {
            $count = User::query()->where('account_id', auth()->user()->account_id)->count();
            if ($count >= auth()->user()->account->num_users) {
                return;
            }
        }

        $user->is_deleted = false;
        $user->save();
        $user->restore();

        $cu = CompanyUser::withTrashed()
                         ->where('user_id', $user->id)
                         ->where('company_id', auth()->user()->company()->id)
                         ->first();

        /* The user may have been deleted from another company than this one, so look at every deleted membership */
        $deleted_at = CompanyUser::onlyTrashed()->where('user_id', $user->id)->toBase()->pluck('deleted_at')->all();

        if ($cu->trashed()) {
            $cu->restore();
        }

        $this->restoreKeysRevokedAt($user->id, $deleted_at);

        event(new UserWasRestored($user, auth()->user(), auth()->user()->company, Ninja::eventVars(auth()->user() ? auth()->user()->id : null)));
    }


    /**
     * The membership's deleted_at as stored. The model casts it to a Unix timestamp,
     * which is not a valid value for the company_tokens.deleted_at column.
     */
    private function rawDeletedAt(CompanyUser $cu): ?string
    {
        return CompanyUser::withTrashed()->whereKey($cu->getKey())->toBase()->value('deleted_at');
    }

    /**
     * Restores a deleted membership and the keys that were revoked when it was deleted.
     * Keys revoked on their own stay revoked, and a membership that was not deleted
     * revives nothing.
     */
    private function restoreCompanyUser(CompanyUser $cu): void
    {
        if (! $cu->trashed()) {
            return;
        }

        $deleted_at = $this->rawDeletedAt($cu);

        $cu->restore();

        $this->restoreKeysRevokedAt($cu->user_id, [$deleted_at]);
    }

    /**
     * Restores the user's keys that a delete revoked at one of these times,
     * in the companies the user still belongs to.
     */
    private function restoreKeysRevokedAt(int $user_id, array $deleted_at): void
    {
        $deleted_at = array_filter($deleted_at);

        if (count($deleted_at) === 0) {
            return;
        }

        CompanyToken::onlyTrashed()
            ->where('user_id', $user_id)
            ->whereIn('deleted_at', $deleted_at)
            ->whereIn('company_id', CompanyUser::query()->where('user_id', $user_id)->select('company_id'))
            ->restore();
    }

    /**
     * If we have multiple users in the system,
     * and there are some that are not admins,
     * we force all companies to large to ensure
     * the queries are appropriate for all users
     *
     * @param  User   $user
     * @return void
     */
    private function verifyCorrectCompanySizeForPermissions(User $user): void
    {
        if (Ninja::isSelfHost() || (Ninja::isHosted() && $user->account->isEnterpriseClient())) {
            $user->account()
               ->whereHas('companies', function ($query) {
                   $query->where('is_large', 0);
               })
               ->whereHas('company_users', function ($query) {
                   $query->where('is_admin', 0);
               })
               ->cursor()->each(function ($account) {
                   $account->companies()->update(['is_large' => true]);
               });
        }
    }

    /**
     * purge a user and all of their data across
     * all companies and accounts.
     *
     * @param  User $user
     * @param  User $new_owner_user
     * @return void
     */
    public function purge(User $user, User $new_owner_user): void
    {

        $notes = $user->present()->name();

        \DB::transaction(function () use ($user, $new_owner_user) {

            $purged_user_company_ids = $user->account
                ->companies()
                ->pluck('id')
                ->all();
                
            /* Remove all of the system tokens for the user */
            $user->tokens()->where('is_system', true)->forceDelete();

            // Relations to transfer user_id to new owner
            $all_relations = [
                'activities', 'bank_integrations', 'bank_transaction_rules',
                'bank_transactions', 'client_contacts', 'company_gateways',
                'company_ledgers', 'company_tokens', 'credit_invitations',
                'designs', 'expense_categories', 'group_settings',
                'invoice_invitations', 'locations', 'payment_terms',
                'quote_invitations', 'purchase_order_invitations',
                'recurring_invoice_invitations', 'recurring_quote_invitations',
                'schedules', 'system_logs', 'task_statuses', 'tax_rates',
                'vendor_contacts', 'webhooks',
                // Models that also have assigned_user_id
                'clients', 'invoices', 'credits', 'quotes', 'payments',
                'expenses', 'tasks', 'projects', 'vendors', 'products',
                'purchase_orders', 'recurring_invoices', 'recurring_expenses',
                'recurring_quotes',
            ];

            foreach ($all_relations as $relation) {
                 $user->{$relation}()
                    ->whereIn('company_id', $purged_user_company_ids)
                    ->update(['user_id' => $new_owner_user->id]);
            }

            // Models with both user_id and assigned_user_id
            $models_with_assigned_user = [
                Client::class, Invoice::class, Credit::class, Quote::class,
                Payment::class, Expense::class, Task::class, Project::class,
                Vendor::class, Product::class, PurchaseOrder::class,
                RecurringInvoice::class, RecurringExpense::class, RecurringQuote::class,
            ];

            foreach ($models_with_assigned_user as $model) {
                // Null out assigned_user_id
                $model::withTrashed()
                    ->whereIn('company_id', $purged_user_company_ids)
                    ->where('assigned_user_id', $user->id)
                    ->update(['assigned_user_id' => null]);
            }

            // Fix scheduler parameters JSON — embedded user_id
            $user->schedules()->each(function ($scheduler) use ($new_owner_user, $user) {
                $params = $scheduler->parameters; // @phpstan-ignore-line
                if (isset($params['user_id']) && $params['user_id'] == $user->id) {
                    $params['user_id'] = $new_owner_user->id;
                    $scheduler->parameters = $params; // @phpstan-ignore-line
                    $scheduler->save();
                }
            });

            // Fix gmail_sending_user_id in company settings
            $old_hashed_id = $user->hashed_id;

            $new_owner_user->account->companies()->cursor()->each(function ($company) use ($old_hashed_id) {
                /** @var \App\Models\Company $company */
                $settings = $company->settings;
                if (isset($settings->gmail_sending_user_id) && $settings->gmail_sending_user_id === $old_hashed_id) {
                    $settings->gmail_sending_user_id = '0';
                    $settings->email_sending_method = 'default';
                    $company->settings = $settings;
                    $company->save();
                }
            });

            $user->forceDelete();

        });

        $company = $new_owner_user->account->default_company ?? $new_owner_user->companies->first();

        event(new UserWasPurged($new_owner_user, $notes, $company, Ninja::eventVars(auth()->user() ? auth()->user()->id : null)));
    }
}
