<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Notices;

use App\Models\Invoice;
use App\Models\User;

/** Who on staff gets a payment notice and what it links to. */
final class Staff
{
    public static function adminInvoiceUrl(Invoice $invoice): string
    {
        // Paymenter places InvoiceResource inside InvoiceCluster.
        return url('/admin/invoice/invoices/' . $invoice->id . '/edit');
    }

    public static function disputeUrl(object $dispute): string
    {
        return 'https://dashboard.stripe.com/' . ($dispute->livemode ? '' : 'test/') . 'disputes/' . $dispute->id;
    }

    public static function invoiceLabel(Invoice $invoice): string
    {
        return $invoice->number ? (string) $invoice->number : __('invoices.proforma_invoice', ['id' => $invoice->id]);
    }

    /** Whether a staff member can open a notice destination, so no page shows details or links they cannot follow. */
    private static function canOpen(User $staff, string $destination): bool
    {
        // Filament checks resource viewAny before the edit page's own permissions.
        $permissions = match ($destination) {
            'invoice' => ['admin.invoices.viewAny', 'admin.invoices.view', 'admin.invoices.update'],
            'audit' => ['admin.audit.viewAny'],
            'gateway' => ['admin.gateways.viewAny', 'admin.gateways.update'],
            'email' => ['admin.email_logs.viewAny', 'admin.email_logs.view'],
        };
        return $staff->role_id !== null && !array_filter($permissions, fn ($permission) => !$staff->hasPermission($permission));
    }

    public static function noticeStaff(string $destination): array
    {
        $recipients = [];
        foreach (User::whereNotNull('role_id')->get() as $candidate) if (self::canOpen($candidate, $destination)) $recipients[] = $candidate;
        return $recipients;
    }

    public static function invoiceNoticeBody(string $type, string $short, string $details): string
    {
        // These types have their complete next step in the native invoice Audit Log.
        // Payment/return reviews retain their full body until the destination has a resolution action/return state.
        return in_array($type, ['reversal', 'fee'], true) ? $short : $details;
    }

    public static function staffPaymentNotices(string $scope, array $notice): array
    {
        $notices = [];
        foreach (self::noticeStaff($scope) as $staff) $notices[] = ['user_id' => $staff->id, 'staff_scope' => $scope] + $notice;
        return $notices;
    }
}
