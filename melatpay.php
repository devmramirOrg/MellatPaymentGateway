<?php

declare(strict_types=1);

/**
 * شروع پرداخت: مبلغ را (به ریال) با GET بدهید.
 *   https://yourdomain.ir/melatpay.php?amount=50000
 *
 * پارامترهای اختیاری:
 *   mobile=09121234567   => ذخیره و بازیابی کارت‌های کاربر در درگاه (شناسه ۱۲ رقمی)
 *   lang=en              => صفحه پرداخت انگلیسی
 */

require __DIR__ . '/melatconfig.php';

$raw = $_GET['amount'] ?? '';

if (!is_string($raw) || $raw === '') {
    melat_page('پرداخت آنلاین', 'warn', '
        <p>مبلغ را به ریال وارد کنید:</p>
        <form method="get">
            <input type="text" name="amount" inputmode="numeric" placeholder="مثلا 50000" autofocus>
            <button type="submit">پرداخت</button>
        </form>');
}

if (!ctype_digit($raw) || strlen($raw) > 12) {
    melat_page('مبلغ نامعتبر', 'err', '<p>مبلغ باید فقط عدد (ریال) باشد.</p><a class="btn" href="melatpay.php">بازگشت</a>');
}

$amount = (int) $raw;
if ($amount < MELAT_MIN_AMOUNT) {
    melat_page('مبلغ نامعتبر', 'err', '<p>حداقل مبلغ ' . number_format(MELAT_MIN_AMOUNT) . ' ریال است.</p><a class="btn" href="melatpay.php">بازگشت</a>');
}

// شماره موبایل اختیاری => شناسه ۱۲ رقمی (98912...)
$mobile = null;
if (isset($_GET['mobile']) && is_string($_GET['mobile']) && $_GET['mobile'] !== '') {
    $digits = preg_replace('/\D/', '', $_GET['mobile']) ?? '';
    if (preg_match('/^09\d{9}$/', $digits)) {
        $mobile = '98' . substr($digits, 1);
    } elseif (preg_match('/^989\d{9}$/', $digits)) {
        $mobile = $digits;
    } else {
        melat_page('شماره موبایل نامعتبر', 'err', '<p>شماره موبایل باید به شکل 09121234567 باشد.</p><a class="btn" href="melatpay.php">بازگشت</a>');
    }
}

$page = (($_GET['lang'] ?? '') === 'en') ? MelatPage::En : MelatPage::Fa;

try {
    $melat = melat();
    $order = melat_create_order($amount);

    try {
        $refId = $melat->payRequest($order['order_id'], $amount, melat_callback_url(), '', MELAT_PAYER_ID);
    } catch (MelatException $e) {
        $order['status']      = 'request_failed';
        $order['fail_reason'] = $e->getMessage();
        melat_save_order($order);
        throw $e;
    }

    // مقدار RefId را سمت سرور نگه می‌داریم تا در بازگشت با آنچه بانک می‌فرستد مقایسه شود
    $order['ref_id'] = $refId;
    $order['status'] = 'pending';
    melat_save_order($order);
    melat_ref_save($refId, $order['order_id']);

    $melat->redirect($refId, $page, mobileNo: $mobile);
} catch (MelatException $e) {
    melat_page('خطا در اتصال به درگاه', 'err', '<p>' . melat_h($e->getMessage()) . '</p><a class="btn" href="melatpay.php">تلاش مجدد</a>');
}