# سرور واسط سرچ کنسول — Smart SEO AI

برنامه‌ای کوچک (یک فایل PHP، بدون وردپرس و بدون دیتابیس) برای سروری که به گوگل دسترسی دارد. داده سرچ کنسول را از گوگل می‌گیرد و به سایت‌های وردپرسی شما که افزونه Smart SEO AI دارند می‌دهد. وقتی سرور سایت اصلی نمی‌تواند به گوگل وصل شود یا اتصال مستقیمش قطع شود، افزونه خودکار از این واسط استفاده می‌کند.

- فقط خواندنی است: فهرست ویژگی‌ها، گزارش Performance و بازرسی آدرس. هیچ آدرس دیگری از گوگل از طریق آن قابل دسترسی نیست.
- هر درخواست با کلید مشترک امضا می‌شود (HMAC-SHA256) و فقط ۵ دقیقه اعتبار دارد.
- هر سایت فقط ویژگی‌هایی را می‌بیند که برای کلیدش مجاز کرده‌اید.
- آخرین پاسخ موفق هر درخواست نگه داشته می‌شود؛ اگر گوگل موقتاً جواب ندهد، همان داده برگردانده می‌شود.
- دسترسی گوگل (کلید حساب سرویس یا ورود با حساب گوگل) فقط روی همین سرور است و هیچ‌وقت به سایت‌ها فرستاده نمی‌شود. دکمه ورود با گوگل با رمز محافظت می‌شود و پس از ۱۰ رمز اشتباه، ۱۵ دقیقه قفل می‌شود.

## نیازها

- هاستی با PHP نسخه 7.4 یا بالاتر، با افزونه‌های `openssl` و `curl` (در تقریباً همه هاست‌ها هست).
- **سرور باید به گوگل دسترسی داشته باشد** (`oauth2.googleapis.com` و `www.googleapis.com`). هاست همان سایتی که به گوگل دسترسی ندارد به کار نمی‌آید.
- گواهی SSL (https). افزونه به آدرس http وصل نمی‌شود.
- ساعت سرور درست باشد (اختلاف بیش از ۵ دقیقه با سرور سایت باعث رد شدن درخواست‌ها می‌شود).

## نصب

### ۱. ساب‌دامین
در پنل هاستی که به گوگل دسترسی دارد یک ساب‌دامین بسازید، مثلاً `gsc.example.com`، و SSL آن را فعال کنید (Let's Encrypt رایگان).

### ۲. فایل‌ها
`smart-seo-ai-relay.zip` را از صفحه انتشار همان نسخه افزونه در GitHub بگیرید، باز کنید و **محتوای پوشه `ssai-relay`** را در پوشه ساب‌دامین بارگذاری کنید، طوری که `index.php` در ریشه ساب‌دامین باشد.
آدرس `https://gsc.example.com/` را باز کنید؛ باید «Not ready: not configured» و یک کلید تصادفی ببینید. آن کلید را یادداشت کنید (هر بار باز کردن صفحه کلید جدیدی نشان می‌دهد؛ یکی کافی است).

### ۳. دسترسی به گوگل — یکی از دو روش

**روش الف: حساب سرویس.** اگر سرچ کنسول ایمیل حساب سرویس را قبول می‌کند:
1. در [Google Cloud Console](https://console.cloud.google.com/)، **Google Search Console API** را فعال کنید (APIs & Services › Library).
2. در «IAM & Admin › Service Accounts» یک حساب سرویس بسازید (بدون نقش)؛ در تب «Keys» گزینه «Add key › Create new key › JSON» را بزنید.
3. در [سرچ کنسول](https://search.google.com/search-console) هر سایت: Settings › Users and permissions › Add user، ایمیل حساب سرویس را با دسترسی **Restricted** اضافه کنید.
4. فایل JSON را **بیرون از پوشه عمومی** بگذارید (مثلاً `/home/USER/gsc-key.json`) و مسیرش را در `service_account` بنویسید.

**روش ب: ورود با حساب گوگل خودتان (OAuth).** اگر سرچ کنسول هنگام افزودن حساب سرویس می‌گوید «Failed to add user: email not found» (باگ شناخته‌شده گوگل برای حساب‌های سرویس تازه)، یا نمی‌خواهید حساب سرویس بسازید:
1. در Google Cloud، **Google Search Console API** را فعال کنید.
2. «APIs & Services › OAuth consent screen» (در نسخه جدید: «Google Auth Platform»):
   - User type: **External**؛ نام برنامه (مثلاً `SSAI Relay`) و ایمیل خودتان را وارد کنید.
   - در «Audience» (یا «Publishing status») برنامه را **Publish / In production** کنید. اگر در حالت **Testing** بماند، گوگل ورود را **هر ۷ روز** باطل می‌کند.
3. «Credentials › Create credentials › OAuth client ID»:
   - Application type: **Web application**
   - Authorized redirect URIs: **آدرس واسط** با اسلش آخر، مثلاً `https://gsc.example.com/` (همان که پایین صفحه واسط نوشته شده).
   - Client ID و Client Secret را کپی کنید.
4. در `config.php` قسمت `oauth` را با این دو پر کنید و یک `admin_password` (دست‌کم ۱۲ نویسه) بگذارید؛ `service_account` را خالی بگذارید.
5. صفحه واسط را باز کنید، رمز را وارد کنید و **Sign in with Google** را بزنید و با حسابی وارد شوید که **Owner** سایت در سرچ کنسول است.
   - چون برنامه را گوگل بازبینی نکرده، صفحه «Google hasn't verified this app» می‌آید: **Advanced › Go to … (unsafe)** را بزنید. این برنامه خودتان است و فقط اجازه خواندن سرچ کنسول را می‌گیرد.
6. صفحه واسط باید «✓ Ready — signed in as …» نشان دهد. در این روش لازم نیست کاربری به سرچ کنسول اضافه کنید.

### ۴. فایل تنظیمات
`config.sample.php` را کپی کنید و نامش را `config.php` بگذارید و پر کنید.

روش الف:
```php
return array(
	'service_account' => '/home/USER/gsc-key.json',
	'clients'         => array(
		'mysite' => array(
			'key'   => 'کلید تصادفی مرحله ۲',
			'sites' => array( 'sc-domain:example.com' ),
		),
	),
);
```

روش ب:
```php
return array(
	'oauth'          => array(
		'client_id'     => '....apps.googleusercontent.com',
		'client_secret' => '....',
	),
	'admin_password' => 'یک رمز طولانی برای دکمه ورود',
	'clients'        => array(
		'mysite' => array(
			'key'   => 'کلید تصادفی مرحله ۲',
			'sites' => array( 'sc-domain:example.com' ),
		),
	),
);
```

نام ویژگی (`sites`) را دقیقاً همان‌طور بنویسید که سرچ کنسول نشان می‌دهد: ویژگی دامنه به شکل `sc-domain:example.com` و ویژگی آدرس به شکل `https://www.example.com/` (با اسلش آخر). برای سایت دوم، ورودی دیگری با کلید جداگانه اضافه کنید.

صفحه واسط را باز کنید: با روش الف باید «✓ Ready» ببینید؛ با روش ب دکمه ورود (مرحله ۳ب-۵). اگر چیزی درست نباشد، همان صفحه دقیقاً می‌گوید چه چیزی (مثلاً «file not found» با مسیر، یا «private_key is damaged»).

### ۵. اتصال افزونه
در وردپرس: **Smart SEO AI › سرچ کنسول › سرور واسط (پشتیبان)**
1. آدرس: `https://gsc.example.com/`
2. کلید: همان کلید config.php
3. «ذخیره و آزمایش سرور واسط» را بزنید. پیام سبز «سرور واسط کار می‌کند» یعنی آماده است.
4. اگر ویژگی سایت خودکار انتخاب نشد، از فهرست «ویژگی (Property) سایت» انتخاب و ذخیره کنید.

اگر اتصال مستقیم هم تنظیم شده باشد، همان اول استفاده می‌شود و واسط فقط وقتی به کار می‌آید که اتصال مستقیم خطا بدهد. اگر تنظیم نشده باشد، همه داده از واسط می‌آید.

## Google Analytics 4 (نسخه ۱.۲.۰ به بعد، اختیاری)

اگر بخش اختیاری «Google Analytics 4» افزونه را روشن کرده‌اید، همین سرور واسط داده Analytics را هم می‌خواند (فقط خواندنی، `analytics.readonly`).

1. فایل `index.php` را با نسخه ۱.۲.۰ عوض کنید (`config.php` و پوشه `data` دست نمی‌خورند).
2. در Google Cloud همان پروژه: APIs & Services › Library › «Google Analytics Data API» و «Google Analytics Admin API» را فعال کنید.
3. روش الف (حساب سرویس): ایمیل حساب سرویس را در Google Analytics › Admin › Property access management با نقش Viewer اضافه کنید.
   روش ب (ورود با گوگل): صفحه واسط را باز کنید، «Sign in with Google again» را بزنید و تیک «See and download your Google Analytics data» را هم بزنید.
4. (اختیاری) برای محدود کردن هر کلید به ویژگی‌های مشخص Analytics، در `clients` بنویسید: `'ga' => array( 'properties/123456789' )`. خالی یعنی همه ویژگی‌هایی که حساب گوگل می‌بیند.

## نگهداری و امنیت

- `config.php` و پوشه `data` را عمومی نکنید. فایل `.htaccess` همراه برنامه روی Apache/LiteSpeed دسترسی به آن‌ها را می‌بندد. پرونده‌های `data` هم PHP هستند و با باز شدن در مرورگر چیزی نشان نمی‌دهند. روی Nginx این را به تنظیمات سایت اضافه کنید:
  `location ~ ^/(config\.php|config\.sample\.php|README\.md|data/) { deny all; }`
- اگر کلید یک سایت لو رفت، کلید جدید در config.php بگذارید و در افزونه هم عوض کنید.
- برای قطع دسترسی یک سایت، ورودی آن را از `clients` حذف کنید.
- به‌روزرسانی: فایل‌های نسخه جدید را جایگزین کنید؛ به `config.php` و `data` دست نزنید.
- پاک کردن کش: محتوای پوشه `data` را حذف کنید (خودش دوباره ساخته می‌شود).

## عیب‌یابی

| پیام | علت و راه حل |
|---|---|
| `bad signature (relay key does not match)` | کلید افزونه و config.php یکی نیستند. |
| `request time is missing or too far…` | ساعت یکی از دو سرور اشتباه است. |
| `this key may not read property …` | آن ویژگی در `sites` همین کلید نیست؛ نام را دقیقاً مثل سرچ کنسول بنویسید. |
| `Google token request failed` | فایل JSON نادرست است، یا سرور واسط به گوگل دسترسی ندارد. |
| `Request had insufficient authentication scopes` (403) / `Search Console access was not granted` | در صفحه اجازه‌های گوگل تیک «View Search Console data for your verified sites» زده نشده. صفحه واسط را باز کنید، «Sign in with Google again» را بزنید و این تیک را حتماً بزنید. نسخه ۱.۱.۲ به بعد همان لحظه ورود این را تشخیص می‌دهد. |
| `not signed in to Google yet` / `sign in again` | روش ب: صفحه واسط را باز کنید و دوباره با گوگل وارد شوید. اگر هر ۷ روز تکرار می‌شود، برنامه OAuth هنوز در حالت Testing است؛ Publish کنید. |
| `redirect_uri_mismatch` (صفحه گوگل) | آدرس واسط با اسلش آخر را دقیقاً در Authorized redirect URIs کلاینت OAuth بگذارید. |
| `Too many wrong passwords` | ۱۵ دقیقه صبر کنید؛ رمز همان `admin_password` در config.php است. |
| `unknown operation` (در بخش Analytics افزونه) | سرور واسط قدیمی‌تر از ۱.۲.۰ است؛ `index.php` را به‌روز کنید. |
| `sufficient permissions` (Analytics) | حساب سرویس یا حساب گوگل به آن ویژگی Analytics دسترسی Viewer ندارد. |
| `Google error (403)` | ایمیل حساب سرویس در سرچ کنسول اضافه نشده یا API فعال نیست. |
| `پاسخ معتبری نداد` در افزونه | آدرس اشتباه است یا PHP روی ساب‌دامین اجرا نمی‌شود؛ آدرس را در مرورگر باز کنید. |
