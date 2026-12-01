<?php

declare(strict_types=1);

/**
 * تنظیمات و توابع مشترک درگاه به‌پرداخت ملت
 * فایل‌های melat.php ، melatpay.php و melatback.php را کنار همین فایل بگذارید.
 */

require_once __DIR__ . '/melat.php';

/* ------------------------------- اطلاعات درگاه ------------------------------- */

/** شماره پایانه (ترمینال) که از به‌پرداخت ملت گرفته‌اید */
const MELAT_TERMINAL_ID = 0;

/** نام کاربری درگاه */
const MELAT_USERNAME = '';

/** رمز عبور درگاه */
const MELAT_PASSWORD = '';

/** شناسه پرداخت کننده (payerId): در محیط تست حتما 0 باشد */
const MELAT_PAYER_ID = 0;

/* ---------------------------------- تنظیمات ---------------------------------- */

/**
 * آدرس کامل melatback.php روی دامنهٔ ثبت‌شده در بانک.
 * اگر null بماند از روی آدرس فعلی ساخته می‌شود؛ در پروداکشن مقدار ثابت بدهید.
 * مثال: 'https://yourdomain.ir/pay/melatback.php'
 * (طبق مستند، به‌جای IP از دامنه استفاده کنید)
 */
const MELAT_CALLBACK_URL = null;

/** آدرس WSDL (عملیاتی) */
const MELAT_WSDL = Melat::WSDL;

/** حداقل مبلغ مجاز به ریال */
const MELAT_MIN_AMOUNT = 1000;

/** پوشه ذخیره سفارش‌ها (ترجیحا بیرون از public_html) */
const MELAT_DATA_DIR = __DIR__ . '/melat_data';

/* -------------------------------- گزینه‌های اختیاری -------------------------------- */

/** کلید 16 کاراکتری هگز برای رمزنگاری شماره کارت (EncPan) - فقط اگر از این قابلیت استفاده می‌کنید */
const MELAT_PAN_KEY = null;

/** کلید 16 کاراکتری هگز برای رمزنگاری کد ملی (ENC / احراز هویت) - توافقی بین پذیرنده و شاپرک */
const MELAT_NATIONAL_CODE_KEY = null;

/** فقط اگر سرور چند IP دارد: IP اعلام‌شده به بانک. مثال: '185.10.20.30' */
const MELAT_BIND_IP = null;

/** فقط اگر IP اعلام‌شده مال یک پراکسی است. مثال: '185.10.20.30:3128' */
const MELAT_PROXY = null;

/* ------------------------------------------------------------------------------ */

function melat(): Melat
{
    if (MELAT_TERMINAL_ID <= 0 || MELAT_USERNAME === '' || MELAT_PASSWORD === '') {
        throw new MelatException('ابتدا شماره پایانه، نام کاربری و رمز عبور را در melatconfig.php وارد کنید.');
    }

    return new Melat(
        terminalId:      MELAT_TERMINAL_ID,
        userName:        MELAT_USERNAME,
        password:        MELAT_PASSWORD,
        defaultCallback: melat_callback_url(),
        panKey:          MELAT_PAN_KEY,
        nationalCodeKey: MELAT_NATIONAL_CODE_KEY,
        bindIp:          MELAT_BIND_IP,
        proxy:           MELAT_PROXY,
        wsdl:            MELAT_WSDL,
    );
}

function melat_callback_url(): string
{
    if (MELAT_CALLBACK_URL !== null) {
        return MELAT_CALLBACK_URL;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? '') === '443';
    $host  = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (!preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host)) {
        throw new MelatException('Host نامعتبر است؛ MELAT_CALLBACK_URL را در تنظیمات مقداردهی کنید.');
    }
    $dir = rtrim(str_replace('\\', '/', dirname((string) $_SERVER['SCRIPT_NAME'])), '/');
    return ($https ? 'https://' : 'http://') . $host . $dir . '/melatback.php';
}

/* ------------------------- ذخیره‌سازی ساده فایلی سفارش‌ها ------------------------- */

function melat_data_dir(): string
{
    if (!is_dir(MELAT_DATA_DIR)) {
        if (!mkdir(MELAT_DATA_DIR, 0700, true) && !is_dir(MELAT_DATA_DIR)) {
            throw new MelatException('ساخت پوشه ذخیره‌سازی ممکن نیست.');
        }
        file_put_contents(MELAT_DATA_DIR . '/.htaccess', "Require all denied\nDeny from all\n");
        file_put_contents(MELAT_DATA_DIR . '/index.html', '');
    }
    return MELAT_DATA_DIR;
}

function melat_order_file(int $orderId): string
{
    return melat_data_dir() . '/ord_' . $orderId . '.json';
}

/**
 * ساخت سفارش جدید با orderId یکتا (long) و ذخیره اتمیک
 * @return array{order_id:int,amount:int,status:string,created_at:string}
 */
function melat_create_order(int $amount): array
{
    for ($i = 0; $i < 10; $i++) {
        $orderId = (int) (time() . random_int(100, 999)); // 13 رقم
        $path    = melat_order_file($orderId);
        $fh      = @fopen($path, 'x');
        if ($fh === false) {
            continue; // تکراری؛ دوباره تلاش
        }
        $order = [
            'order_id'   => $orderId,
            'amount'     => $amount,
            'status'     => 'created',
            'created_at' => date('Y-m-d H:i:s'),
        ];
        fwrite($fh, json_encode($order, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        fclose($fh);
        return $order;
    }
    throw new MelatException('ساخت شماره سفارش یکتا ممکن نشد.');
}

function melat_save_order(array $order): void
{
    $json = json_encode($order, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (file_put_contents(melat_order_file((int) $order['order_id']), $json, LOCK_EX) === false) {
        throw new MelatException('ذخیره سفارش ممکن نیست؛ دسترسی نوشتن پوشه را بررسی کنید.');
    }
}

function melat_load_order(int $orderId): ?array
{
    $file = melat_order_file($orderId);
    if (!is_file($file)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($file), true);
    return is_array($data) ? $data : null;
}

/* ایندکس RefId => orderId (برای وقتی که بانک در حالت انصراف SaleOrderId نمی‌فرستد) */

function melat_ref_file(string $refId): string
{
    return melat_data_dir() . '/ref_' . hash('sha256', $refId) . '.txt'; // RefId حساس به حروف است
}

function melat_ref_save(string $refId, int $orderId): void
{
    file_put_contents(melat_ref_file($refId), (string) $orderId, LOCK_EX);
}

function melat_ref_lookup(string $refId): ?int
{
    $file = melat_ref_file($refId);
    if (!is_file($file)) {
        return null;
    }
    $v = trim((string) file_get_contents($file));
    return ctype_digit($v) ? (int) $v : null;
}

/* ثبت اتمیک SaleReferenceId برای جلوگیری از پردازش دوباره */

function melat_saleref_file(int $saleRef): string
{
    return melat_data_dir() . '/sale_' . $saleRef . '.txt';
}

function melat_saleref_used(int $saleRef): bool
{
    return is_file(melat_saleref_file($saleRef));
}

/** false یعنی قبلا ثبت شده */
function melat_saleref_claim(int $saleRef, int $orderId): bool
{
    $fh = @fopen(melat_saleref_file($saleRef), 'x');
    if ($fh === false) {
        return false;
    }
    fwrite($fh, (string) $orderId);
    fclose($fh);
    return true;
}

/* ---------------------------------- خروجی HTML ---------------------------------- */

function melat_h(?string $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** @param 'ok'|'err'|'warn' $kind */
function melat_page(string $title, string $kind, string $bodyHtml): never
{
    $color = ['ok' => '#16a34a', 'err' => '#dc2626', 'warn' => '#d97706'][$kind] ?? '#334155';
    echo '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . melat_h($title) . '</title><style>'
        . 'body{font-family:Tahoma,Vazirmatn,sans-serif;background:#f1f5f9;margin:0;padding:24px;color:#0f172a}'
        . '.card{max-width:520px;margin:40px auto;background:#fff;border-radius:14px;padding:28px;box-shadow:0 4px 20px rgba(0,0,0,.08)}'
        . 'h1{font-size:20px;margin:0 0 14px;color:' . $color . '}'
        . 'table{width:100%;border-collapse:collapse;margin-top:14px}'
        . 'td{padding:9px 6px;border-bottom:1px solid #e2e8f0;font-size:14px}td:first-child{color:#64748b;width:42%}'
        . 'a.btn,button{display:inline-block;margin-top:18px;padding:10px 18px;border-radius:8px;background:#0f172a;color:#fff;text-decoration:none;border:0;font:inherit;cursor:pointer}'
        . 'input{padding:9px;border:1px solid #cbd5e1;border-radius:8px;font:inherit;width:100%;box-sizing:border-box;margin-bottom:8px}'
        . '.note{color:#64748b;font-size:13px}'
        . '</style></head><body><div class="card"><h1>' . melat_h($title) . '</h1>' . $bodyHtml . '</div></body></html>';
    exit;
}