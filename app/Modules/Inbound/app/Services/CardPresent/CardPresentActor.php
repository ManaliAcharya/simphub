<?php

namespace Modules\Inbound\Services\CardPresent;

/**
 * Who pressed the button, as the user id TerminalHub records (requested_by, approved_by...:
 * 1 to 64 of A-Z a-z 0-9 _ . : @ -). An admin is simphub_user_{id}; a merchant signed in to
 * their portal is simphub_acct_{account id}; an admin viewing as the client stays the admin.
 */
final class CardPresentActor
{
    public static function current(): ?string
    {
        if ($user = auth()->user()) {
            return 'simphub_user_'.$user->getAuthIdentifier();
        }

        $session = request()->attributes->get('merchant_session');
        if ($session) {
            if ($session->is_impersonation && $session->impersonated_by_user_id) {
                return 'simphub_user_'.$session->impersonated_by_user_id;
            }
            if ($session->clientAccount) {
                return 'simphub_acct_'.$session->clientAccount->id;
            }
        }

        return null;
    }

    /** A readable name for an actor id on SimpHub's screens. */
    public static function label(?string $actor): string
    {
        if ($actor === null || $actor === '') {
            return '—';
        }
        if (preg_match('/^simphub_user_(\d+)$/', $actor, $m)) {
            $name = \App\Models\User::query()->whereKey((int) $m[1])->value('name');

            return $name ? $name.' (admin)' : $actor;
        }
        if (preg_match('/^simphub_acct_(.+)$/', $actor, $m)) {
            $email = \Modules\Auth\Models\ClientAccount::query()->whereKey($m[1])->value('email');

            return $email ?: 'Merchant account';
        }

        return $actor;
    }
}
