<?php

namespace App\Domains\TachlyIntegration\Http\Controllers;

use App\Domains\Invoicing\Enums\InvoiceLineType;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Services\InvoiceNumberGenerator;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Upstream's public `POST /invoices` validates only description/quantity/
 * unit_price (min 0)/vat_rate_id per line and silently drops `type`, so every
 * line lands as an Item: a fuel-credit deduction was ADDED to the total, and a
 * negative rounding adjustment was rejected outright. This flips chosen lines
 * of a DRAFT invoice to `discount` (Invoice::recalculate() subtracts those) and
 * recalculates — Tachly creates the draft via the public API, calls this, then
 * finalizes. Only ever touches draft invoices of the addressed club's org.
 *
 * tachly#727: it also stores the QR reference Tachly printed on its own QR bill.
 * Gäld's `ensureQrReference()` keeps a reference that is already set, so the
 * finalized invoice carries the reference the pilot pays, and a bank statement
 * imported in Gäld matches it exactly. The public API has no field for it.
 */
class InvoiceLineTypeController extends Controller
{
    /**
     * @urlParam tachlyClubId string required
     * @urlParam invoiceId string required Gäld invoice UUID (as returned by POST /invoices).
     * @bodyParam discount_positions int[] required 0-based position (in creation order) of each line to turn into a discount line.
     * @bodyParam qr_reference string A 27-digit QR reference (QRR, mod-10 check digit) to store on the draft. Omitted: Gäld builds its own at finalize.
     * @bodyParam as_credit_note bool Turn the draft into a credit note (CN number, type credit_note). Used when the net is owed TO the customer: the caller inverts the lines so the net is positive; postToLedger then credits receivables by |total|.
     */
    public function applyDiscounts(Request $request, string $tachlyClubId, string $invoiceId): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'discount_positions' => ['present', 'array'],
            'discount_positions.*' => ['integer', 'min:0'],
            'as_credit_note' => ['sometimes', 'boolean'],
            'qr_reference' => ['sometimes', 'nullable', 'string', 'regex:/^\d{27}$/'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'code' => 'validation_error'], 422);
        }
        $positions = array_map('intval', $validator->validated()['discount_positions']);
        $asCreditNote = (bool) ($validator->validated()['as_credit_note'] ?? false);
        $qrReference = $validator->validated()['qr_reference'] ?? null;
        if ($qrReference !== null && ! self::hasValidCheckDigit($qrReference)) {
            return response()->json(['message' => 'The qr_reference check digit is wrong.', 'code' => 'validation_error'], 422);
        }

        $organization = Organization::withoutGlobalScopes()->where('tachly_club_id', $tachlyClubId)->first();
        if ($organization === null) {
            return response()->json(['message' => "No organization provisioned for tachly_club_id={$tachlyClubId}", 'code' => 'not_found'], 404);
        }
        app(CurrentOrganization::class)->set($organization);

        $invoice = Invoice::query()->whereKey($invoiceId)->first();
        if ($invoice === null) {
            return response()->json(['message' => 'Invoice not found.', 'code' => 'not_found'], 404);
        }
        if ($invoice->status !== InvoiceStatus::Draft) {
            return response()->json(['message' => 'Only draft invoices can be changed.', 'code' => 'not_draft'], 409);
        }

        DB::transaction(function () use ($invoice, $positions, $asCreditNote, $qrReference, $organization) {
            $lines = $invoice->lines()->orderBy('sort_order')->orderBy('id')->get()->values();
            foreach ($positions as $position) {
                $line = $lines->get($position);
                if ($line === null) {
                    continue;
                }
                $line->type = InvoiceLineType::Discount;
                $line->calculateAndSave();
            }
            $invoice->recalculate();

            if ($asCreditNote) {
                $invoice->type = InvoiceType::CreditNote;
                $invoice->number = app(InvoiceNumberGenerator::class)->next((string) $organization->id, 'CN');
                $invoice->save();
            }

            if ($qrReference !== null) {
                $invoice->updateQuietly(['qr_reference' => $qrReference, 'qr_type' => 'QRR']);
            }
        });

        $invoice->refresh();

        return response()->json([
            'subtotal' => (string) $invoice->subtotal,
            'total' => (string) $invoice->total,
            'qr_reference' => $invoice->qr_reference,
        ]);
    }

    /** Swiss QRR: the last digit is the recursive mod-10 check digit of the first 26. */
    private static function hasValidCheckDigit(string $reference): bool
    {
        $table = [0, 9, 4, 6, 8, 2, 7, 1, 3, 5];
        $carry = 0;
        foreach (str_split(substr($reference, 0, 26)) as $digit) {
            $carry = $table[($carry + (int) $digit) % 10];
        }

        return (10 - $carry) % 10 === (int) $reference[26];
    }
}
