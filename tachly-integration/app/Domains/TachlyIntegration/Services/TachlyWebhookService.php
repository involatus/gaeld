<?php

namespace App\Domains\TachlyIntegration\Services;

use App\Domains\Api\Enums\WebhookEvent;
use App\Domains\Api\Models\Webhook;
use App\Domains\Organizations\Models\Organization;
use InvalidArgumentException;

/**
 * Registers the webhook Tachly receives payments through (tachly#723).
 *
 * Upstream's own `/api/v1/webhooks` CRUD is gated by `organization.edit`, which the
 * Tachly org token deliberately doesn't carry (see `token_abilities`). Registering
 * here, behind the internal shared secret, keeps the org token's scope as it is.
 *
 * Idempotent per (organization, url): a second call re-activates the same webhook
 * and sets its events, never creates a duplicate. The secret is returned on every
 * call (it is stored encrypted, so decryptable), so a Tachly retry that failed to
 * save it the first time still gets a working one without rotating it.
 */
class TachlyWebhookService
{
    /**
     * @param  string[]  $events
     * @return array{webhook_id: string, secret: string, was_already_registered: bool}
     */
    public function ensure(string $tachlyClubId, string $url, array $events): array
    {
        $organization = Organization::withoutGlobalScopes()
            ->where('tachly_club_id', $tachlyClubId)
            ->first();

        if ($organization === null) {
            throw new InvalidArgumentException("No organization provisioned for tachly_club_id={$tachlyClubId}");
        }

        foreach ($events as $event) {
            if (! WebhookEvent::isValid($event)) {
                throw new \DomainException("The event '{$event}' is not a valid webhook event.");
            }
        }

        $webhook = Webhook::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->where('url', $url)
            ->first();

        // Without model events: Webhook is Auditable (spatie activitylog, logAll()), which would
        // copy the signing secret into the org's activity log. organization_id is set by hand,
        // so BelongsToOrganization's creating hook isn't needed; HasUuids sets the id on insert.
        if ($webhook !== null) {
            Webhook::withoutEvents(fn () => $webhook->update(['events' => array_values($events), 'is_active' => true]));

            return ['webhook_id' => $webhook->id, 'secret' => $webhook->secret, 'was_already_registered' => true];
        }

        $webhook = Webhook::withoutEvents(fn () => Webhook::create([
            'organization_id' => $organization->id,
            'url' => $url,
            'secret' => Webhook::generateSecret(),
            'events' => array_values($events),
            'is_active' => true,
        ]));

        return ['webhook_id' => $webhook->id, 'secret' => $webhook->secret, 'was_already_registered' => false];
    }
}
