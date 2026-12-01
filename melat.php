<?php

declare(strict_types=1);

/**
 * کلاس اتصال به درگاه پرداخت اینترنتی به‌پرداخت ملت (بانک ملت)
 * بر اساس مستند «دروازه پرداخت اینترنتی بانک ملت - نگارش 1.29»
 *
 * نیازمندی: PHP 8.3 یا بالاتر (روی 8.4 هم کار می‌کند) + افزونه‌های soap و openssl
 *
 * فقط اطلاعات را بدهید؛ کلاس کارهای زیر را انجام می‌دهد:
 *  - bpPayRequest / bpChargePayRequest / bpDynamicPayRequest / bpCumulativeDynamicPayRequest
 *  - هدایت مشتری به صفحه پرداخت (فارسی / انگلیسی / خرید کالای ایرانی)
 *  - bpVerifyRequest / bpSettleRequest / bpInquiryRequest / bpReversalRequest
 *  - bpRefundRequest / bpRefundToPANRequest
 *  - فرایند کامل تایید پرداخت (verifyPurchase) طبق نکات امنیتی مستند
 *
 * نکته: IP سرور شما باید قبلا به «به‌پرداخت ملت» اعلام شده باشد (در غیر این صورت خطای 421).
 */

/* =========================================================================
 *  Enumها و Exception و DTOها
 * ========================================================================= */

/** صفحهٔ پرداخت */
enum MelatPage: string
{
    case Fa     = 'pgwchannel/startpay.mellat';      // فارسی
    case En     = 'pgwchannel/enstartpay.mellat';    // انگلیسی
    case Credit = 'pgwCreditchannel/startpay.mellat'; // خرید اعتباری کالای ایرانی

    public function url(): string
    {
        return Melat::BASE_URL . '/' . $this->value;
    }
}

/** نتیجهٔ فرایند تایید پرداخت */
enum MelatVerifyStatus: string
{
    case Verified              = 'verified';               // تایید و واریز موفق
    case VerifiedSettlePending = 'verified_settle_pending'; // تایید شد ولی Settle باید دوباره زده شود
    case Canceled              = 'canceled';
    case Failed                = 'failed';
    case Invalid               = 'invalid';                // عدم تطابق RefId / SaleOrderId
    case DuplicateSale         = 'duplicate_sale';
    case VerifyFailed          = 'verify_failed';
    case Reversed              = 'reversed';
}

class MelatException extends RuntimeException
{
}

/** خطای ارتباط (timeout، SOAP Fault، قطع شبکه) */
final class MelatConnectionException extends MelatException
{
}

/** پارامترهای بازگشتی از بانک (POST) */
final readonly class MelatCallback
{
    public function __construct(
        public ?string $refId,
        public ?int $resCode,
        public ?int $saleOrderId,
        public ?int $saleReferenceId,
        public ?string $cardHolderPan,
        public ?string $creditCardSaleResponseDetail,
        public ?int $finalAmount,
    ) {
    }

    /** خواندن از $_POST و $_GET (یا آرایهٔ دلخواه) */
    public static function fromArray(?array $input = null): self
    {
        $in = array_change_key_case($input ?? [...$_GET, ...$_POST], CASE_LOWER);

        $str = static fn (string $k): ?string => isset($in[$k]) && is_scalar($in[$k]) ? trim((string) $in[$k]) : null;
        $int = static function (string $k) use ($in): ?int {
            if (!isset($in[$k]) || !is_scalar($in[$k])) {
                return null;
            }
            $v = trim((string) $in[$k]);
            return preg_match('/^-?\d+$/', $v) ? (int) $v : null;
        };

        return new self(
            refId:                        $str('refid'),
            resCode:                      $int('rescode'),
            saleOrderId:                  $int('saleorderid'),
            saleReferenceId:              $int('salereferenceid'),
            cardHolderPan:                $str('cardholderpan'),
            creditCardSaleResponseDetail: $str('creditcardsaleresponsedetail'),
            finalAmount:                  $int('finalamount'),
        );
    }
}

/** نتیجهٔ verifyPurchase */
final readonly class MelatVerifyResult
{
    public function __construct(
        public MelatVerifyStatus $status,
        public string $message,
        public MelatCallback $callback,
        public ?int $verifyCode = null,
        public ?int $settleCode = null,
    ) {
    }

    /** پرداخت قطعی شده (وجه از مشتری کسر و تایید شده) */
    public function paid(): bool
    {
        return $this->status === MelatVerifyStatus::Verified
            || $this->status === MelatVerifyStatus::VerifiedSettlePending;
    }

    /** واریز (Settle) هم انجام شده */
    public function settled(): bool
    {
        return $this->status === MelatVerifyStatus::Verified;
    }
}

/* =========================================================================
 *  کلاس اصلی
 * ========================================================================= */

final class Melat
{
    public const string BASE_URL = 'https://bpm.shaparak.ir';
    public const string WSDL     = 'https://bpm.shaparak.ir/pgwchannel/services/pgw?wsdl';

    /** جدول 11 مستند: کدهای پاسخ ResCode */
    public const array RES_CODES = [
        0   => 'تراکنش با موفقیت انجام شد.',
        11  => 'شماره کارت نامعتبر است.',
        12  => 'موجودی کافی نیست.',
        13  => 'رمز نادرست است.',
        14  => 'تعداد دفعات وارد کردن رمز بیش از حد مجاز است.',
        15  => 'کارت نامعتبر است.',
        16  => 'دفعات برداشت وجه بیش از حد مجاز است.',
        17  => 'کاربر از انجام تراکنش منصرف شده است.',
        18  => 'تاریخ انقضای کارت گذشته است.',
        19  => 'مبلغ برداشت وجه بیش از حد مجاز است.',
        111 => 'صادر کننده کارت نامعتبر است.',
        112 => 'خطای سوییچ صادر کننده کارت.',
        113 => 'پاسخی از صادر کننده کارت دریافت نشد.',
        114 => 'دارنده کارت مجاز به انجام این تراکنش نیست.',
        21  => 'پذیرنده نامعتبر است.',
        23  => 'خطای امنیتی رخ داده است.',
        24  => 'اطلاعات کاربری پذیرنده نامعتبر است.',
        25  => 'مبلغ نامعتبر است.',
        31  => 'پاسخ نامعتبر است.',
        32  => 'فرمت اطلاعات وارد شده صحیح نمی‌باشد.',
        33  => 'حساب نامعتبر است.',
        34  => 'خطای سیستمی.',
        35  => 'تاریخ نامعتبر است.',
        41  => 'شماره درخواست تکراری است.',
        42  => 'تراکنش Sale یافت نشد.',
        43  => 'قبلا درخواست Verify داده شده است (تراکنش پیشتر با موفقیت تایید شده).',
        44  => 'درخواست Verify یافت نشد.',
        45  => 'تراکنش Settle شده است.',
        46  => 'تراکنش Settle نشده است.',
        47  => 'تراکنش Settle یافت نشد.',
        48  => 'تراکنش Reverse شده است.',
        412 => 'شناسه قبض نادرست است.',
        413 => 'شناسه پرداخت نادرست است.',
        414 => 'سازمان صادر کننده قبض نامعتبر است.',
        415 => 'زمان جلسه کاری به پایان رسیده است.',
        416 => 'خطا در ثبت اطلاعات.',
        417 => 'شناسه پرداخت کننده نامعتبر است.',
        418 => 'اشکال در تعریف اطلاعات مشتری.',
        419 => 'تعداد دفعات ورود اطلاعات از حد مجاز گذشته است.',
        421 => 'IP نامعتبر است (IP سرور شما به بانک اعلام نشده است).',
        51  => 'تراکنش تکراری است.',
        54  => 'تراکنش مرجع موجود نیست.',
        55  => 'تراکنش نامعتبر است.',
        61  => 'خطا در واریز.',
        62  => 'مسیر بازگشت به سایت در دامنه ثبت شده برای پذیرنده قرار ندارد.',
        98  => 'سقف استفاده از رمز ایستا به پایان رسیده است.',
        995 => 'تعلق کارت بانکی به مشتری احراز نشد.',
    ];

    private ?SoapClient $soap = null;

    /**
     * @param int         $terminalId      شماره پایانه
     * @param string      $userName        نام کاربری
     * @param string      $password        رمز عبور
     * @param string|null $defaultCallback آدرس بازگشت پیش‌فرض (باید در دامنهٔ ثبت‌شده باشد)
     * @param string|null $panKey          کلید 16 رقمی هگز برای رمزنگاری شماره کارت (EncPan)
     * @param string|null $nationalCodeKey کلید 16 رقمی هگز برای رمزنگاری کد ملی (ENC)
     * @param int         $timeout         تایم‌اوت (ثانیه)
     * @param string|null $bindIp          IP خروجی (مثلا '185.1.2.3'). null => اجبار IPv4
     * @param string|null $proxy           پراکسی به‌صورت host:port
     * @param string      $wsdl            آدرس WSDL
     */
    public function __construct(
        private readonly int $terminalId,
        private readonly string $userName,
        private readonly string $password,
        private readonly ?string $defaultCallback = null,
        private readonly ?string $panKey = null,
        private readonly ?string $nationalCodeKey = null,
        private readonly int $timeout = 30,
        private readonly ?string $bindIp = null,
        private readonly ?string $proxy = null,
        private readonly string $wsdl = self::WSDL,
    ) {
        if ($terminalId <= 0 || $userName === '' || $password === '') {
            throw new MelatException('شماره پایانه، نام کاربری و رمز عبور الزامی است.');
        }
    }

    public static function errorMessage(int $code): string
    {
        return self::RES_CODES[$code] ?? "کد پاسخ ناشناخته: {$code}";
    }

    /* =====================================================================
     *  ۱) درخواست پرداخت (دریافت RefId)
     * ===================================================================== */

    /**
     * bpPayRequest - درخواست پرداخت
     *
     * @param int        $orderId        شماره درخواست (یکتا)
     * @param int        $amount         مبلغ به ریال
     * @param int|string $payerId        شناسه پرداخت کننده (در محیط تست 0)
     * @return string RefId
     */
    public function payRequest(
        int $orderId,
        int $amount,
        ?string $callbackUrl = null,
        string $additionalData = '',
        int|string $payerId = 0,
    ): string {
        return $this->requestRefId('bpPayRequest', $orderId, $amount, $callbackUrl, $additionalData, $payerId);
    }

    /** bpChargePayRequest - پرداخت مبلغ شارژ تلفن همراه (additionalData را با chargeTopUpData/chargeVoucherData بسازید) */
    public function chargePayRequest(
        int $orderId,
        int $amount,
        string $additionalData,
        ?string $callbackUrl = null,
        int|string $payerId = 0,
    ): string {
        return $this->requestRefId('bpChargePayRequest', $orderId, $amount, $callbackUrl, $additionalData, $payerId);
    }

    /** additionalData شارژ مستقیم (TopUp): "1,09121234567" */
    public function chargeTopUpData(string $mobile): string
    {
        $mobile = preg_replace('/\D/', '', $mobile) ?? '';
        if (!preg_match('/^(?:09|989)\d{9}$/', $mobile)) {
            throw new MelatException('شماره موبایل نامعتبر است.');
        }
        return '1,' . $mobile;
    }

    /**
     * additionalData شارژ سریالی (Voucher): "2,OperatorCode,Serial"
     * @param int $operator 1=ایرانسل 2=همراه اول 6=رایتل 7=شاتل
     */
    public function chargeVoucherData(int $operator, string $serial): string
    {
        if (!in_array($operator, [1, 2, 6, 7], true)) {
            throw new MelatException('کد اپراتور باید یکی از 1، 2، 6 یا 7 باشد.');
        }
        return "2,{$operator},{$serial}";
    }

    /** bpDynamicPayRequest - پرداخت نوع دو (با کد شناسه حساب واریزی) */
    public function dynamicPayRequest(
        int $orderId,
        int $amount,
        int $subServiceId,
        ?string $callbackUrl = null,
        string $additionalData = '',
        int|string $payerId = 0,
    ): string {
        return $this->requestRefId('bpDynamicPayRequest', $orderId, $amount, $callbackUrl, $additionalData, $payerId, [
            'subServiceId' => $subServiceId,
        ]);
    }

    /**
     * bpCumulativeDynamicPayRequest - پرداخت تجمیعی (حداکثر 10 حساب؛ مجموع مبالغ = مبلغ کل)
     *
     * @param list<array{subServiceId:int,amount:int,payerId?:int|string}> $items
     */
    public function cumulativeDynamicPayRequest(
        int $orderId,
        int $amount,
        array $items,
        ?string $callbackUrl = null,
    ): string {
        if ($items === [] || count($items) > 10) {
            throw new MelatException('تعداد حساب‌های پرداخت تجمیعی باید بین 1 تا 10 باشد.');
        }

        $sum   = 0;
        $parts = [];
        foreach ($items as $it) {
            if (!isset($it['subServiceId'], $it['amount'])) {
                throw new MelatException('هر آیتم باید subServiceId و amount داشته باشد.');
            }
            $sum    += (int) $it['amount'];
            $parts[] = (int) $it['subServiceId'] . ',' . (int) $it['amount'] . ',' . ($it['payerId'] ?? '');
        }
        if ($sum !== $amount) {
            throw new MelatException("مجموع مبالغ ({$sum}) با مبلغ کل ({$amount}) برابر نیست.");
        }

        // قالب مستند: "88,140000,108;74,12000,;"
        $additionalData = implode(';', $parts) . ';';

        return $this->requestRefId('bpCumulativeDynamicPayRequest', $orderId, $amount, $callbackUrl, $additionalData, null);
    }

    /**
     * هسته مشترک درخواست‌های پرداخت. ترتیب پارامترها دقیقا مطابق جدول‌های مستند است.
     */
    private function requestRefId(
        string $method,
        int $orderId,
        int $amount,
        ?string $callbackUrl,
        string $additionalData,
        int|string|null $payerId,
        array $extra = [],
    ): string {
        if ($orderId <= 0) {
            throw new MelatException('شماره درخواست (orderId) باید عددی مثبت و یکتا باشد.');
        }
        if ($amount <= 0) {
            throw new MelatException('مبلغ باید بزرگتر از صفر باشد (ریال).');
        }
        if ($this->len($additionalData) > 1000) {
            throw new MelatException('additionalData حداکثر 1000 کاراکتر است.');
        }

        $callbackUrl ??= $this->defaultCallback;
        if ($callbackUrl === null || !preg_match('#^https?://#i', $callbackUrl)) {
            throw new MelatException('callBackUrl باید آدرس کامل (ترجیحا با دامنه، نه IP) باشد.');
        }

        [$date, $time] = $this->now();

        $params = [
            'terminalId'     => $this->terminalId,
            'userName'       => $this->userName,
            'userPassword'   => $this->password,
            'orderId'        => $orderId,
            'amount'         => $amount,
            'localDate'      => $date,
            'localTime'      => $time,
            'additionalData' => $additionalData,
            'callBackUrl'    => $callbackUrl,
        ];
        if ($payerId !== null) {
            $params['payerId'] = (string) $payerId;
        }
        $params += $extra;

        // پاسخ به شکل "0,RefId"
        $ret = trim((string) $this->call($method, $params));
        [$codeStr, $refId] = array_pad(explode(',', $ret, 2), 2, '');
        $code = (int) trim($codeStr);

        if ($code !== 0 || trim($refId) === '') {
            throw new MelatException(self::errorMessage($code), $code);
        }
        return trim($refId);
    }

    /* =====================================================================
     *  ۲) هدایت مشتری به صفحه پرداخت
     * ===================================================================== */

    /**
     * ساخت فرم HTML (POST خودکار) برای رفتن به درگاه
     *
     * @param string      $mobileNo      شناسه ۱۲ رقمی کاربر (مثلا 989121231111) برای ذخیرهٔ کارت‌ها
     * @param string|null $pan           شماره کارت (کلاس آن را رمزنگاری و به‌صورت EncPan می‌فرستد)
     * @param int|null    $panHiddenMode 0 = نمایش کامل شماره کارت، 1 = فقط 4 رقم آخر
     * @param string|null $nationalCode  کد ملی دارنده کارت (رمزنگاری و به‌صورت ENC فرستاده می‌شود)
     */
    public function redirectForm(
        string $refId,
        MelatPage $page = MelatPage::Fa,
        ?string $mobileNo = null,
        ?string $pan = null,
        ?int $panHiddenMode = null,
        ?string $nationalCode = null,
        ?string $merchantName = null,
        ?string $merchantAddress = null,
        ?string $cartItem = null,
    ): string {
        if ($refId === '') {
            throw new MelatException('RefId خالی است.');
        }

        $fields = ['RefId' => $refId]; // RefId حساس به حروف است؛ دست‌کاری نشود

        if ($mobileNo !== null && $mobileNo !== '') {
            if (!preg_match('/^\d{12}$/', $mobileNo)) {
                throw new MelatException('MobileNo باید شناسه ۱۲ رقمی باشد (مثلا 989121231111).');
            }
            $fields['MobileNo'] = $mobileNo;
        }
        if ($pan !== null && $pan !== '') {
            $fields['EncPan']     = $this->encryptPan($pan);
            $fields['HiddenMode'] = (string) ($panHiddenMode ?? 1);
        }
        if ($nationalCode !== null && $nationalCode !== '') {
            $fields['ENC'] = $this->encryptNationalCode($nationalCode);
        }
        if ($merchantName !== null) {
            $fields['merchantName'] = $merchantName;
        }
        if ($merchantAddress !== null) {
            $fields['merchantAddress'] = $merchantAddress;
        }
        if ($cartItem !== null) {
            $fields['CartItem'] = $cartItem;
        }

        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $inputs = '';
        foreach ($fields as $name => $value) {
            $inputs .= '<input type="hidden" name="' . $e((string) $name) . '" value="' . $e((string) $value) . '">';
        }

        // بانک هدر Referer را (برای تطبیق دامنه) اجباری می‌داند؛ پس referrer نباید حذف شود.
        return '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="utf-8">'
            . '<meta name="referrer" content="origin"><title>انتقال به درگاه</title></head>'
            . '<body onload="document.getElementById(\'melat\').submit()">'
            . '<form id="melat" method="post" action="' . $e($page->url()) . '">'
            . $inputs
            . '<noscript><button type="submit">ادامه پرداخت</button></noscript>'
            . '</form></body></html>';
    }

    /** چاپ فرم هدایت و پایان اسکریپت */
    public function redirect(string $refId, MelatPage $page = MelatPage::Fa, ?string $mobileNo = null, ?string $pan = null, ?int $panHiddenMode = null, ?string $nationalCode = null, ?string $merchantName = null, ?string $merchantAddress = null, ?string $cartItem = null): never
    {
        if (!headers_sent()) {
            header('Referrer-Policy: origin');
            header('Content-Type: text/html; charset=UTF-8');
        }
        echo $this->redirectForm($refId, $page, $mobileNo, $pan, $panHiddenMode, $nationalCode, $merchantName, $merchantAddress, $cartItem);
        exit;
    }

    /* =====================================================================
     *  ۳) رمزنگاری EncPan و ENC (DES - ECB)
     * ===================================================================== */

    /** شماره کارت (16 رقم) => EncPan  (DES/ECB/NoPadding طبق مستند) */
    public function encryptPan(string $pan): string
    {
        $pan = preg_replace('/\D/', '', $pan) ?? '';
        if (strlen($pan) !== 16) {
            throw new MelatException('شماره کارت باید 16 رقم باشد.');
        }
        return $this->desEcb($this->panKey, $pan, false);
    }

    /** کد ملی => ENC  (DES/ECB/PKCS5Padding طبق مستند) */
    public function encryptNationalCode(string $nationalCode): string
    {
        $nationalCode = preg_replace('/\D/', '', $nationalCode) ?? '';
        if (strlen($nationalCode) !== 10) {
            throw new MelatException('کد ملی باید 10 رقم باشد.');
        }
        return $this->desEcb($this->nationalCodeKey, $nationalCode, true);
    }

    /**
     * DES/ECB. مستند، رشتهٔ ارقام را "هگز" در نظر می‌گیرد (hexToBytes).
     * DES تکی در OpenSSL 3 غیرفعال است؛ DES = 3DES با سه کلید یکسان، پس از des-ede3 استفاده می‌شود.
     */
    private function desEcb(?string $hexKey, string $hexData, bool $pkcs5): string
    {
        if ($hexKey === null || !preg_match('/^[0-9A-Fa-f]{16}$/', $hexKey)) {
            throw new MelatException('کلید رمزنگاری (16 کاراکتر هگز) در تنظیمات مقداردهی نشده یا نامعتبر است.');
        }
        $key  = hex2bin($hexKey);
        $data = hex2bin($hexData);
        if ($key === false || $data === false) {
            throw new MelatException('ورودی رمزنگاری نامعتبر است.');
        }
        if (!$pkcs5 && strlen($data) % 8 !== 0) {
            throw new MelatException('طول داده برای NoPadding باید مضرب 8 بایت باشد.');
        }

        $flags = OPENSSL_RAW_DATA | ($pkcs5 ? 0 : OPENSSL_ZERO_PADDING);
        $out   = openssl_encrypt($data, 'des-ede3', $key . $key . $key, $flags);
        if ($out === false) {
            throw new MelatException('رمزنگاری با openssl ناموفق بود.');
        }
        return strtoupper(bin2hex($out));
    }

    /* =====================================================================
     *  ۴) پردازش بازگشت از بانک
     * ===================================================================== */

    public function parseCallback(?array $input = null): MelatCallback
    {
        return MelatCallback::fromArray($input);
    }

    /**
     * فرایند کامل تایید پرداخت (طبق نکات امنیتی مستند):
     *  1) تطابق دقیق RefId و SaleOrderId بازگشتی با مقادیر ذخیره‌شده سمت شما
     *  2) بررسی ResCode (۰ = موفق، ۱۷ = انصراف)
     *  3) bpVerifyRequest  (کد 0 یا 43 = تایید)
     *     - در صورت قطع ارتباط: bpInquiryRequest و در صورت نامشخص بودن bpReversalRequest
     *  4) bpSettleRequest  (کد 0 یا 45 = موفق)
     *
     * @param string                $expectedRefId   RefId ذخیره‌شده هنگام bpPayRequest
     * @param int                   $expectedOrderId orderId ذخیره‌شده هنگام bpPayRequest
     * @param bool                  $settle          بعد از Verify، Settle هم زده شود
     * @param (callable(int):bool)|null $isSaleRefUsed true => این SaleReferenceId قبلا پردازش شده
     */
    public function verifyPurchase(
        MelatCallback $cb,
        string $expectedRefId,
        int $expectedOrderId,
        bool $settle = true,
        ?callable $isSaleRefUsed = null,
    ): MelatVerifyResult {
        $res = static fn (MelatVerifyStatus $s, string $m, ?int $v = null, ?int $st = null): MelatVerifyResult
            => new MelatVerifyResult($s, $m, $cb, $v, $st);

        // ۱) تطابق RefId / SaleOrderId (اگر یکی نخواند، verify نزنید)
        if ($cb->refId === null || $cb->refId === '' || !hash_equals($expectedRefId, $cb->refId)) {
            return $res(MelatVerifyStatus::Invalid, 'RefId بازگشتی با تراکنش شما مطابقت ندارد.');
        }
        if ($cb->saleOrderId !== null && $cb->saleOrderId !== $expectedOrderId) {
            return $res(MelatVerifyStatus::Invalid, 'SaleOrderId بازگشتی با سفارش شما مطابقت ندارد.');
        }

        // ۲) ResCode
        if ($cb->resCode === null) {
            return $res(MelatVerifyStatus::Invalid, 'کد پاسخ (ResCode) دریافت نشد.');
        }
        if ($cb->resCode === 17) {
            return $res(MelatVerifyStatus::Canceled, self::errorMessage(17));
        }
        if ($cb->resCode !== 0) {
            return $res(MelatVerifyStatus::Failed, self::errorMessage($cb->resCode));
        }
        if ($cb->saleOrderId !== $expectedOrderId || $cb->saleReferenceId === null || $cb->saleReferenceId <= 0) {
            return $res(MelatVerifyStatus::Invalid, 'SaleOrderId یا SaleReferenceId معتبر دریافت نشد.');
        }
        if ($isSaleRefUsed !== null && $isSaleRefUsed($cb->saleReferenceId)) {
            return $res(MelatVerifyStatus::DuplicateSale, 'این تراکنش قبلا پردازش شده است.');
        }

        $saleRef = $cb->saleReferenceId;

        // ۳) Verify
        try {
            $verifyCode = $this->verifyRequest($expectedOrderId, $expectedOrderId, $saleRef);
        } catch (MelatConnectionException) {
            // نتیجه نامشخص: ابتدا استعلام، اگر باز هم نامشخص بود Reversal
            $verifyCode = null;
            try {
                $inq = $this->inquiryRequest($expectedOrderId, $expectedOrderId, $saleRef);
                if ($inq === 0) {
                    $verifyCode = 0;
                }
            } catch (MelatConnectionException) {
                // ادامه
            }
            if ($verifyCode === null) {
                try {
                    $rev = $this->reversalRequest($expectedOrderId, $expectedOrderId, $saleRef);
                    if ($rev === 0 || $rev === 48) {
                        return $res(MelatVerifyStatus::Reversed, 'وضعیت تراکنش نامشخص بود؛ برگشت وجه درخواست شد.');
                    }
                } catch (MelatConnectionException) {
                    // ادامه
                }
                return $res(MelatVerifyStatus::VerifyFailed, 'ارتباط با بانک برقرار نشد؛ در صورت کسر وجه، تراکنش خودکار برگشت می‌خورد.');
            }
        }

        if ($verifyCode !== 0 && $verifyCode !== 43) {
            return $res(MelatVerifyStatus::VerifyFailed, self::errorMessage($verifyCode), $verifyCode);
        }

        if (!$settle) {
            return $res(MelatVerifyStatus::Verified, 'تراکنش تایید شد.', $verifyCode);
        }

        // ۴) Settle
        try {
            $settleCode = $this->settleRequest($expectedOrderId, $expectedOrderId, $saleRef);
        } catch (MelatConnectionException) {
            $settleCode = null;
        }

        if ($settleCode === 0 || $settleCode === 45) {
            return $res(MelatVerifyStatus::Verified, 'پرداخت تایید و واریز شد.', $verifyCode, $settleCode);
        }

        return $res(
            MelatVerifyStatus::VerifiedSettlePending,
            'پرداخت تایید شد ولی Settle موفق نبود؛ باید دوباره settleRequest زده شود.',
            $verifyCode,
            $settleCode,
        );
    }

    /* =====================================================================
     *  ۵) Verify / Settle / Inquiry / Reversal / Refund
     * ===================================================================== */

    /** @return int کد پاسخ (0 یا 43 = موفق) */
    public function verifyRequest(int $orderId, int $saleOrderId, int $saleReferenceId): int
    {
        return $this->saleOp('bpVerifyRequest', $orderId, $saleOrderId, $saleReferenceId);
    }

    /** @return int کد پاسخ (0 یا 45 = موفق) */
    public function settleRequest(int $orderId, int $saleOrderId, int $saleReferenceId): int
    {
        return $this->saleOp('bpSettleRequest', $orderId, $saleOrderId, $saleReferenceId);
    }

    /** استعلام تراکنش - مفید وقتی نتیجهٔ Verify نامشخص است */
    public function inquiryRequest(int $orderId, int $saleOrderId, int $saleReferenceId): int
    {
        return $this->saleOp('bpInquiryRequest', $orderId, $saleOrderId, $saleReferenceId);
    }

    /** برگشت وجه (حداکثر 3 ساعت بعد از Verify و تا پایان روز، به شرط Settle نشدن) */
    public function reversalRequest(int $orderId, int $saleOrderId, int $saleReferenceId): int
    {
        return $this->saleOp('bpReversalRequest', $orderId, $saleOrderId, $saleReferenceId);
    }

    /**
     * bpRefundRequest - استرداد کل یا بخشی از مبلغ (فقط بعد از Settle)
     * orderId هر درخواست استرداد باید یکتا باشد.
     */
    public function refundRequest(int $orderId, int $saleOrderId, int $saleReferenceId, int $refundAmount): int
    {
        if ($refundAmount <= 0) {
            throw new MelatException('مبلغ استرداد باید بزرگتر از صفر باشد.');
        }
        return $this->saleOp('bpRefundRequest', $orderId, $saleOrderId, $saleReferenceId, ['refundAmount' => $refundAmount]);
    }

    /**
     * bpRefundToPANRequest - استرداد مبلغ به کارت مشخص یا به کارت یک تراکنش
     * فقط یکی از $pan یا $saleReferenceId را بدهید.
     *
     * @return array{code:int,referenceNumber:?string,raw:mixed}
     */
    public function refundToPanRequest(int $orderId, int $amount, ?string $pan = null, ?int $saleReferenceId = null, ?string $mobileNumber = null): array
    {
        if (($pan === null) === ($saleReferenceId === null)) {
            throw new MelatException('دقیقا یکی از PAN یا SaleReferenceId باید مقدار داشته باشد.');
        }
        if ($amount <= 0) {
            throw new MelatException('مبلغ باید بزرگتر از صفر باشد.');
        }

        // نام پارامترها دقیقا مطابق جدول 7 مستند
        $params = [
            'terminalId' => $this->terminalId,
            'User'       => $this->userName,
            'Password'   => $this->password,
        ];
        if ($pan !== null) {
            $params['PAN'] = preg_replace('/\D/', '', $pan) ?? '';
        }
        if ($saleReferenceId !== null) {
            $params['SaleReferenceId'] = $saleReferenceId;
        }
        $params['Amount']  = $amount;
        $params['orderId'] = $orderId;
        if ($mobileNumber !== null && $mobileNumber !== '') {
            $params['mobileNumber'] = $mobileNumber;
        }

        $ret = $this->call('bpRefundToPANRequest', $params);

        // خروجی: ResponseCode + ReferenceNumber (رشته "کد,شماره" یا شیء)
        if (is_object($ret) || is_array($ret)) {
            $arr = array_change_key_case((array) json_decode((string) json_encode($ret), true), CASE_LOWER);
            return [
                'code'            => (int) ($arr['responsecode'] ?? $arr['rescode'] ?? -1),
                'referenceNumber' => isset($arr['referencenumber']) ? (string) $arr['referencenumber'] : null,
                'raw'             => $ret,
            ];
        }
        [$c, $ref] = array_pad(explode(',', trim((string) $ret), 2), 2, null);
        return ['code' => (int) $c, 'referenceNumber' => $ref !== null ? trim($ref) : null, 'raw' => $ret];
    }

    private function saleOp(string $method, int $orderId, int $saleOrderId, int $saleReferenceId, array $extra = []): int
    {
        $params = [
            'terminalId'      => $this->terminalId,
            'userName'        => $this->userName,
            'userPassword'    => $this->password,
            'orderId'         => $orderId,
            'saleOrderId'     => $saleOrderId,
            'saleReferenceId' => $saleReferenceId,
            ...$extra,
        ];

        $ret = trim((string) $this->call($method, $params));
        if (!preg_match('/^-?\d+/', $ret, $m)) {
            throw new MelatException("پاسخ نامعتبر از بانک ({$method}): " . substr($ret, 0, 100));
        }
        return (int) $m[0];
    }

    /* =====================================================================
     *  ابزارهای داخلی
     * ===================================================================== */

    /** طول رشته به کاراکتر (بدون وابستگی اجباری به mbstring) */
    private function len(string $s): int
    {
        return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : (int) preg_match_all('/./su', $s);
    }

    /** @return array{0:string,1:string} [YYYYMMDD, HHMMSS] به وقت تهران */
    private function now(): array
    {
        $d = new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran'));
        return [$d->format('Ymd'), $d->format('His')];
    }

    /** لیست توابع و نوع پارامترهای WSDL (برای عیب‌یابی نام فیلدها) */
    public function describe(): array
    {
        return [
            'functions' => $this->client()->__getFunctions() ?? [],
            'types'     => $this->client()->__getTypes() ?? [],
        ];
    }

    private function client(): SoapClient
    {
        if ($this->soap !== null) {
            return $this->soap;
        }

        // بدون bindIp، اتصال روی IPv4 اجبار می‌شود (IP ثبت‌شده در بانک معمولا IPv4 است)
        $bind = $this->bindIp !== null && $this->bindIp !== ''
            ? (str_contains($this->bindIp, ':') ? $this->bindIp : $this->bindIp . ':0')
            : '0:0';

        $context = stream_context_create([
            'socket' => ['bindto' => $bind],
            'http'   => ['timeout' => $this->timeout],
            'ssl'    => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);

        $options = [
            'soap_version'       => SOAP_1_1,
            'encoding'           => 'UTF-8',
            'exceptions'         => true,
            'trace'              => false,
            'connection_timeout' => 15,
            'cache_wsdl'         => WSDL_CACHE_DISK,
            'stream_context'     => $context,
        ];
        if ($this->proxy !== null && $this->proxy !== '') {
            [$host, $port] = array_pad(explode(':', $this->proxy, 2), 2, '8080');
            $options['proxy_host'] = $host;
            $options['proxy_port'] = (int) $port;
        }

        try {
            return $this->soap = new SoapClient($this->wsdl, $options);
        } catch (SoapFault $e) {
            throw new MelatConnectionException('اتصال به سرویس بانک (WSDL) ممکن نشد: ' . $e->getMessage(), 0, $e);
        }
    }

    /** فراخوانی SOAP و برگرداندن مقدار return */
    private function call(string $method, array $params): mixed
    {
        $prevTimeout = ini_set('default_socket_timeout', (string) $this->timeout);
        try {
            $result = $this->client()->__soapCall($method, [$params]);
        } catch (SoapFault $e) {
            throw new MelatConnectionException("خطای ارتباط با بانک ({$method}): " . $e->getMessage(), 0, $e);
        } finally {
            if ($prevTimeout !== false) {
                ini_set('default_socket_timeout', $prevTimeout);
            }
        }

        if (is_object($result) && property_exists($result, 'return')) {
            return $result->return;
        }
        return $result;
    }
}