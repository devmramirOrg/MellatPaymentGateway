<?php

declare(strict_types=1);

/**
 * صفحه بازگشت از درگاه ملت (Back Call):
 * اطلاعات بازگشتی را می‌گیرد، تطابق RefId و SaleOrderId را کنترل می‌کند،
 * Verify و Settle می‌زند و نتیجه را نمایش می‌دهد.
 */

require __DIR__ . '/melatconfig.php';

/** جدول جزئیات */
function melat_details(array $rows): string
{
    $html = '<table>';
    foreach ($rows as $label => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $html .= '<tr><td>' . melat_h((string) $label) . '</td><td dir="ltr" style="text-align:right">' . melat_h((string) $value) . '</td></tr>';
    }
    return $html . '</table>';
}

function melat_success_page(array $order): never
{
    melat_page('پرداخت با موفقیت انجام شد', 'ok',
        '<p>پرداخت شما تایید شد. لطفا کد رهگیری را نگه دارید.</p>'
        . melat_details([
            'مبلغ (ریال)'               => number_format((int) $order['amount']),
            'شماره سفارش'               => $order['order_id'] ?? null,
            'کد رهگیری (SaleReference)' => $order['sale_reference_id'] ?? null,
            'شماره کارت'                => $order['card'] ?? null,
            'مبلغ نهایی پس از تخفیف'    => isset($order['final_amount']) ? number_format((int) $order['final_amount']) : null,
            'زمان'                      => $order['paid_at'] ?? null,
        ])
        . '<a class="btn" href="melatpay.php">پرداخت جدید</a>');
}

try {
    $melat = melat();
    $cb    = $melat->parseCallback();

    if ($cb->refId === null || $cb->refId === '' || $cb->resCode === null) {
        melat_page('درخواست نامعتبر', 'err', '<p>اطلاعاتی از درگاه دریافت نشد.</p><a class="btn" href="melatpay.php">بازگشت</a>');
    }

    // پیدا کردن سفارش: اول با SaleOrderId، اگر نبود (مثلا انصراف) با RefId
    $orderId = $cb->saleOrderId ?? melat_ref_lookup($cb->refId);
    $order   = $orderId !== null ? melat_load_order($orderId) : null;

    if ($order === null || empty($order['ref_id'])) {
        melat_page('سفارش یافت نشد', 'err', '<p>سفارش مربوط به این پرداخت پیدا نشد.</p>'
            . melat_details(['کد رهگیری' => $cb->saleReferenceId]));
    }

    // رفرش صفحه بعد از پرداخت موفق: دوباره Verify نمی‌زنیم
    if (in_array($order['status'] ?? '', ['paid', 'paid_settle_pending'], true)) {
        melat_success_page($order);
    }

    $result = $melat->verifyPurchase(
        $cb,
        (string) $order['ref_id'],
        (int) $order['order_id'],
        true,
        static fn (int $saleRef): bool => melat_saleref_used($saleRef),
    );

    if ($result->paid()) {
        // درخواست هم‌زمان دیگری ممکن است همین تراکنش را ثبت کرده باشد
        if (!melat_saleref_claim((int) $cb->saleReferenceId, (int) $order['order_id'])) {
            $order = melat_load_order((int) $order['order_id']) ?? $order;
            if (in_array($order['status'] ?? '', ['paid', 'paid_settle_pending'], true)) {
                melat_success_page($order);
            }
            melat_page('تراکنش تکراری', 'warn', '<p>این تراکنش قبلا پردازش شده است.</p>');
        }

        $order = [
            ...$order,
            'status'            => $result->settled() ? 'paid' : 'paid_settle_pending',
            'sale_reference_id' => $cb->saleReferenceId,
            'card'              => $cb->cardHolderPan,
            'final_amount'      => $cb->finalAmount,
            'verify_code'       => $result->verifyCode,
            'settle_code'       => $result->settleCode,
            'paid_at'           => date('Y-m-d H:i:s'),
        ];
        melat_save_order($order);

        // اینجا سفارش را در سیستم خود نهایی کنید (فعال‌سازی سرویس، ارسال کالا و ...)
        // اگر status برابر paid_settle_pending بود، با یک کرون settleRequest را دوباره بزنید.

        melat_success_page($order);
    }

    // ----- حالت‌های ناموفق -----
    $order['status']      = $result->status->value;
    $order['fail_reason'] = $result->message;
    melat_save_order($order);

    $title = match ($result->status) {
        MelatVerifyStatus::Canceled => 'پرداخت لغو شد',
        MelatVerifyStatus::Reversed => 'پرداخت برگشت خورد',
        default                     => 'پرداخت ناموفق بود',
    };

    $note = match ($result->status) {
        MelatVerifyStatus::Canceled => '',
        default => '<p class="note">در صورت کسر وجه از حساب شما، مبلغ به‌صورت خودکار به حساب‌تان بازگردانده می‌شود.</p>',
    };

    melat_page(
        $title,
        $result->status === MelatVerifyStatus::Canceled ? 'warn' : 'err',
        '<p>' . melat_h($result->message) . '</p>'
        . melat_details([
            'شماره سفارش'  => $order['order_id'] ?? null,
            'کد پاسخ'      => $cb->resCode,
            'کد رهگیری'    => $cb->saleReferenceId,
        ])
        . $note
        . '<a class="btn" href="melatpay.php">تلاش مجدد</a>',
    );
} catch (MelatException $e) {
    melat_page('خطا در تایید پرداخت', 'err',
        '<p>ارتباط با بانک برای تایید پرداخت برقرار نشد. اگر وجه از حساب شما کسر شده، تراکنش به‌صورت خودکار برگشت می‌خورد.</p>'
        . '<p class="note">' . melat_h($e->getMessage()) . '</p>');
}