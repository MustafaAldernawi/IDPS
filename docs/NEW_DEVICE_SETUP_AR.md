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

1. افتح **PowerShell** ونزّل المشروع. إذا ظهر أن `git` غير موجود فثبّته بالأمر `winget install Git.Git` ثم افتح نافذة جديدة:

   ```powershell
   git clone https://github.com/MustafaAldernawi/IDPS.git
   cd IDPS
   ```

2. شغّل الإعداد مرة واحدة:

   ```powershell
   powershell -ExecutionPolicy Bypass -File scripts\setup-new-device.ps1
   ```

   السكربت يفحص PowerShell 7 وPHP وNode.js وPython وMySQL وComposer، ويعرض الناقص. اكتب `y` ليثبّته من مصادره الرسمية، ووافق إذا طلب Windows الإذن.

3. افتح نافذة PowerShell جديدة داخل مجلد المشروع وشغّل المنظومة. هذا هو الأمر الذي تحتاجه في كل مرة:

   ```powershell
   pwsh scripts\local-runtime.ps1 -Action start
   ```

للإيقاف استخدم `stop` بدل `start`.

- **من عنده Laragon:** شغّل MySQL من Laragon قبل الإعداد وقبل كل تشغيل، والسكربت يستخدمها. إذا كان لحساب `root` كلمة مرور، اكتبها قبل الإعداد في `$env:IDPS_SETUP_PASSWORD`.
- **من ليس عنده Laragon:** لا يحتاجه. قاعدة البيانات تُنشأ داخل مجلد المشروع، وتعمل وتتوقف مع المنظومة.
- ضع المشروع في مسار بحروف إنجليزية فقط، مثل `C:\IDPS`.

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

سكربت Mac جُرّب من البداية إلى تسجيل الدخول على نسخة نظيفة، بـPHP 8.4.1 وMySQL 26.10. سكربت Windows جُرّب على جهاز Windows نظيف في GitHub، من تثبيت البرامج إلى فتح الصفحة والإيقاف (`.github/workflows/windows-setup.yml`). لم يُجرّب بعد مع Laragon.
