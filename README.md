# Paymenting – Crypto Payments for OpenCart 4

Accept USDT, TRX, BTC and other cryptocurrencies in OpenCart **4.0.2.x and 4.1.x** through the
[Paymenting](https://paymenting.io) gateway. The customer pays on the secure Paymenting page; the order
is updated automatically by signed webhooks and a background re-check.

**Download:** [paymenting.ocmod.zip](https://account.paymenting.io/downloads/opencart/paymenting.ocmod.zip)

`src/` is the root of that package: to build it yourself, zip the contents of `src/` as `paymenting.ocmod.zip`.
`src/system/library/paymenting_core/` is shared by all Paymenting integrations and is generated; do not edit it.

## Install

1. Keep the file name **`paymenting.ocmod.zip`** — OpenCart uses it as the extension folder name.
2. Admin → **Extensions → Installer** → Upload `paymenting.ocmod.zip`, then click **Install** (the green +) next to it.
3. **Extensions → Extensions** → type **Payments** → **Paymenting – Crypto Payments** → **Install**, then **Edit**.
4. Enter the **API key** (`pk_…`) and **Secret key** (`sk_…`) from the Paymenting panel → My websites → your site
   (the site must be approved first). Turn **Status** on and **Save**. The page shows whether the connection works and
   whether your store currency is accepted.
5. Choose the order statuses (defaults: Processing / Pending / Canceled / Failed) and, if you like, a fixed
   cryptocurrency, payment window and payment page language.
6. You do **not** need to enter a webhook URL anywhere — it is sent with every payment.
7. Background re-check: installing adds a `paymenting` job to **System → Maintenance → Cron Jobs** (OpenCart runs
   it at most hourly; make sure the server calls OpenCart's cron URL shown on that page). For faster updates, call the
   **Direct cron URL** shown on the extension page every 5 minutes from your server.
8. Recommended: **System → Settings → your store → Server → Session SameSite = Lax**. With `Strict`, browsers drop the
   session cookie when the customer comes back from the payment page, so the cart is not emptied on the success page.

Uninstalling (Extensions → Payments) removes the settings, the `paymenting_payment` table and the cron job.

## نصب (فارسی)

۱. نام فایل را **`paymenting.ocmod.zip`** نگه دارید؛ اپن‌کارت از آن به‌عنوان نام پوشهٔ افزونه استفاده می‌کند.

۲. پیشخوان ← **افزونه‌ها ← نصب‌کنندهٔ افزونه** ← فایل `paymenting.ocmod.zip` را بارگذاری کنید و سپس دکمهٔ **نصب** (+ سبز) کنار آن را بزنید.

۳. **افزونه‌ها ← افزونه‌ها** ← نوع **پرداخت‌ها** ← **Paymenting – Crypto Payments** ← **نصب** و سپس **ویرایش**.

۴. **کلید API** (`pk_…`) و **کلید محرمانه** (`sk_…`) را از پنل پیمنتینگ ← سایت‌های من ← سایت خودتان بردارید (سایت باید پیش‌تر تأیید شده باشد). **وضعیت** را روشن کنید و **ذخیره** را بزنید. همان صفحه نشان می‌دهد که اتصال برقرار است و واحد پول فروشگاه پذیرفته می‌شود یا نه.

۵. وضعیت‌های سفارش را انتخاب کنید (پیش‌فرض: Processing / Pending / Canceled / Failed) و در صورت نیاز ارز ثابت، مهلت پرداخت و زبان صفحهٔ پرداخت را تنظیم کنید.

۶. نشانی وبهوک را **جایی وارد نکنید**؛ با هر پرداخت فرستاده می‌شود.

۷. بررسی خودکار: با نصب، کار `paymenting` به **سیستم ← نگهداری ← کارهای زمان‌بندی‌شده** افزوده می‌شود (اپن‌کارت آن را حداکثر ساعتی اجرا می‌کند؛ مطمئن شوید سرور نشانی کرون اپن‌کارت را که در همان صفحه آمده فراخوانی می‌کند). برای به‌روزرسانی سریع‌تر، **نشانی مستقیم کرون** را که در صفحهٔ افزونه آمده هر ۵ دقیقه از سرور فراخوانی کنید.

۸. پیشنهاد: **سیستم ← تنظیمات ← فروشگاه ← سرور ← Session SameSite = Lax**. با حالت `Strict` مرورگر هنگام بازگشت مشتری از صفحهٔ پرداخت کوکی نشست را نمی‌فرستد و سبد خرید در صفحهٔ موفقیت خالی نمی‌شود.

با حذف افزونه (افزونه‌ها ← پرداخت‌ها) تنظیمات، جدول `paymenting_payment` و کار زمان‌بندی‌شده پاک می‌شوند.
