# تشغيل IDPS على جهاز جديد

هذا الدليل يجهّز نسخة تجربة على جهازك. أرقامها تجريبية، وتبقى على جهازك وحده: ما يدخله شخص لا يظهر عند غيره.

لا تشغّل سكربت الإعداد على جهاز فيه نسخة عمل. السكربت يتوقف وحده إذا وجد إعدادًا سابقًا.

## جهاز Mac

1. ثبّت [Homebrew](https://brew.sh)، ثم افتح Terminal وثبّت البرامج:

   ```bash
   brew install git php@8.4 composer node mysql@8.4 python@3.13 libomp
   ```

2. نزّل المشروع وادخل إلى مجلده:

   ```bash
   git clone https://github.com/MustafaAldernawi/IDPS.git && cd IDPS
   ```

3. شغّل الإعداد مرة واحدة. يستغرق عدة دقائق حسب سرعة الإنترنت:

   ```bash
   scripts/setup-new-device.sh
   ```

4. شغّل المنظومة. هذا هو الأمر الوحيد الذي تحتاجه في كل مرة:

   ```bash
   scripts/local-runtime.sh start
   ```

للإيقاف استخدم `stop` بدل `start`.

## جهاز Windows

1. ثبّت البرامج التالية:
   - [Git](https://git-scm.com) و[PowerShell 7](https://aka.ms/powershell) و[Composer](https://getcomposer.org)
   - [Laragon](https://laragon.org) مع MySQL 8.4 وPHP 8.4.1 أو أحدث
   - [Node.js](https://nodejs.org) 24.12 أو أحدث
   - [Python](https://www.python.org) 3.13، مع اختيار **Add to PATH** أثناء التثبيت
2. من إعدادات PHP في Laragon فعّل: `pdo_mysql` و`zip` و`gd` و`mbstring` و`fileinfo` و`openssl`.
3. افتح Laragon وشغّل MySQL.
4. افتح **PowerShell 7** ونزّل المشروع:

   ```powershell
   git clone https://github.com/MustafaAldernawi/IDPS.git
   cd IDPS
   ```

5. شغّل الإعداد مرة واحدة:

   ```powershell
   ./scripts/setup-new-device.ps1
   ```

   إذا كان لحساب `root` في MySQL كلمة مرور، اكتبها قبل الإعداد في `$env:IDPS_SETUP_PASSWORD`.

6. شغّل المنظومة. هذا هو الأمر الذي تحتاجه في كل مرة، بعد تشغيل Laragon:

   ```powershell
   ./scripts/local-runtime.ps1 -Action start
   ```

للإيقاف استخدم `stop` بدل `start`.

## الدخول

افتح <http://127.0.0.1:5173>. الحسابات وكلمة مرورها في الملف `.local/demo-accounts.json` داخل مجلد المشروع. كل حساب يمثل دورًا مختلفًا. لا ترفع هذا الملف ولا ترسله.

## إذا توقف الإعداد

اقرأ آخر سطر: يذكر البرنامج الناقص أو الخطوة التي فشلت. أصلح السبب وشغّل أمر الإعداد نفسه مرة أخرى. إعادة الإعداد تمسح بيانات التجربة وتبنيها من جديد.

## العمل على الكود

- أنشئ فرعًا باسم مهمتك، ثم افتح Pull Request. لا ترفع إلى `v1` مباشرة:

  ```bash
  git switch -c feat/my-task
  ```

- اقرأ [AGENTS.md](../AGENTS.md) قبل التعديل.
- لا ترفع ملفات المصفاة أو `.env` أو مجلد `.local`.

## حالة التجربة

سكربت Mac جُرّب من البداية إلى تسجيل الدخول على نسخة نظيفة، بـPHP 8.4.1 وMySQL 26.10. سكربت Windows لم يُجرّب بعد على جهاز Windows.
