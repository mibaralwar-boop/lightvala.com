# Lightvala v0.7.0 — Hostinger File Manager से अपडेट (हिंदी गाइड)

**स्थिति: अभी DEPLOY नहीं हुआ है।** यह पैकेज बना है और टेस्ट हुआ है; lightvala.com पर अभी भी **v0.6.0** चल रहा है
(8 नवंबर 2026, 14:29 IST की read-only जाँच: `app.js?v=c46d488906c2`, `app.css?v=331d9d410df9`)।
आप नीचे के स्टेप खुद करेंगे। कोई PIN/पासवर्ड/टोकन किसी को (Claude को भी) न भेजें।

## आपको क्या मिला

| फ़ाइल | काम |
|---|---|
| `LIGHTVALA_PRODUCTION_DEPLOY_ONLY_v0.7.0.zip` | नया कोड (103 फ़ाइलें)। **सिर्फ़ कोड** — कोई config, पासवर्ड, बैकअप, मीडिया, staging नहीं |
| `LIGHTVALA_ROLLBACK_TO_v0.6.0_CODE_ONLY.zip` | वापसी (rollback) के लिए आज का चल रहा v0.6.0 कोड — live फ़ाइलों से byte-by-byte वही |
| `LIGHTVALA_DEPLOY_SHA256SUMS.txt` | ZIP की SHA-256 पहचान |

**SHA-256 (v0.7.0 ZIP):** `LIGHTVALA_DEPLOY_SHA256SUMS.txt` की पहली लाइन देखें। Windows पर जाँच: `certutil -hashfile LIGHTVALA_PRODUCTION_DEPLOY_ONLY_v0.7.0.zip SHA256` — नंबर बिल्कुल वही होना चाहिए, नहीं तो अपलोड न करें।

**डेटाबेस में कोई बदलाव नहीं।** v0.7.0 को भी वही schema `005_backup_tracking` चाहिए जो अभी live है — कोई migration नहीं चलेगी।
इसलिए rollback भी सिर्फ़ फ़ाइलों का है (डेटा वैसा ही रहता है)।

## ZIP खोलने पर फ़ोल्डर ऐसा बनेगा

ZIP के अंदर `public_html/` नाम का फ़ोल्डर **नहीं** है। इसका सामान सीधे `public_html` के अंदर जाता है:

```
domains/lightvala.com/public_html/
├── .htaccess          (नया: www → lightvala.com, /staging-lightvala/ → 404)
├── index.html  app.js  app.css
├── api/  (.htaccess, index.php)
├── i18n/ (hi.json, en.json)
├── install/ (लॉक रहता है)
└── app/
    ├── src/  migrations/  bin/  release.json
    ├── config/   ← ZIP में सिर्फ़ .htaccess + index.html; आपका config.php, config.extra.php, installed.lock.php वैसे ही रहेंगे
    └── storage/  ← ZIP में सिर्फ़ सुरक्षा वाली .htaccess/index.html; backups, media, logs, releases वैसे ही रहेंगे
```

ZIP कुछ भी **delete नहीं** करता। `.user.ini`, `.env`, `staging-lightvala/` और बाकी सब वैसे ही रहते हैं।

---

## स्टेप (कंप्यूटर पर hPanel; फ़ोन पर भी यही मेन्यू)

### A. पहले बैकअप (ज़रूरी — इसके बिना आगे न बढ़ें)
1. hPanel → **Websites → lightvala.com → Files → Backups** खोलें। सबसे नए **Files** और **Database** बैकअप डाउनलोड करें
   (या phpMyAdmin → lightvala का production database → **Export** → Quick → SQL)। इन्हें अपने कंप्यूटर/ड्राइव में सुरक्षित रखें।
   ⚠ यह फ़ाइल किसी चैट/AI/ईमेल में न डालें — इसमें सबका डेटा है।
2. ऐप का अपना encrypted बैकअप: hPanel → **Advanced → Cron Jobs** → Custom → कमांड:
   `/opt/alt/php83/usr/bin/php /home/u245900320/domains/lightvala.com/public_html/app/bin/backup.php --manual`
   समय अगले 2 मिनट का रखें। चलने के बाद **यह cron तुरंत delete करें** (रोज़ वाला पुराना backup cron न छेड़ें)।
3. lightvala.com पर Admin लॉगिन → **Settings → System** → "Backups" में नया **manual ✓🔒** बैकअप दिखना चाहिए। उसका नाम लिख लें
   (यही वापसी का बिंदु है)। Security check **PASS** होना चाहिए।
4. ये तीनों नोट करें: बैकअप का नाम ____, समय ____, Database फ़ाइल का साइज़ ____।

### B. ZIP अपलोड
5. hPanel → **File Manager** → `domains/lightvala.com/` खोलें (**public_html के ऊपर वाला फ़ोल्डर**, ताकि ZIP वेब से डाउनलोड न हो सके)।
6. **Upload** → `LIGHTVALA_PRODUCTION_DEPLOY_ONLY_v0.7.0.zip` चुनें। साइज़ लगभग **0.24 MB** (244 KB) दिखना चाहिए।

### C. Extract (कम भीड़ वाले समय पर, जैसे रात — इसमें 1 मिनट से कम लगता है)
7. ZIP पर right-click → **Extract** → destination में **`public_html`** चुनें / लिखें (पूरा पथ `domains/lightvala.com/public_html`)।
8. "फ़ाइल पहले से है" पूछे तो **Overwrite / Replace** चुनें।
9. जाँचें: `public_html/index.html` अभी-अभी बदला हुआ दिखे, और `public_html/LIGHTVALA_PRODUCTION_DEPLOY_ONLY_v0.7.0/` या
   `public_html/public_html/` जैसा कोई **नया फ़ोल्डर न बना हो**। बन गया हो तो उसे delete करें और स्टेप 7 सही destination से दोहराएँ।
10. `domains/lightvala.com/` से ZIP फ़ाइल **delete** करें।

### D. CDN cache साफ़ करें
11. hPanel → lightvala.com → **Performance → CDN** → **Flush cache / Purge all** (live साइट पर Hostinger CDN `hcdn` चालू है)।
    फिर ब्राउज़र में lightvala.com एक बार "Hard refresh" करें।

### E. जाँच (5 मिनट) — सब ✓ हो तभी काम पूरा
12. `https://lightvala.com/api/v1/health` → `"status":"ok"`, `"db":true`, `"upgrade_pending":false` ✓
13. Admin लॉगिन (वेब) → **Settings → System**: App version **v0.7.0**, DB version `005_backup_tracking`, कोई pending नहीं ✓
14. Settings → **Security check → PASS** ✓
15. किसी मज़दूर का ledger / cashbook खोलें — रकम पहले जैसी ✓ (कोई नई एंट्री नहीं बननी चाहिए)
16. `https://www.lightvala.com` खोलें → अपने-आप `https://lightvala.com` पर जाए ✓
17. `https://lightvala.com/staging-lightvala/` → "404 / नहीं मिला" ✓ (staging.lightvala.com अभी वैसा ही चलेगा — उसे बाद में अलग से बंद करेंगे)
18. `https://lightvala.com/app/config/config.php` और `https://lightvala.com/.env` → **403 Forbidden** ✓
19. नया Android ऐप (नीचे) से लॉगिन ✓

कोई भी ✗ हो → नीचे **Rollback** करें और Claude को सिर्फ़ ✗ वाला नंबर + स्क्रीनशॉट (बिना पासवर्ड) बताएँ।

## Rollback (≈ 2 मिनट, डेटा पर असर नहीं)
1. `LIGHTVALA_ROLLBACK_TO_v0.6.0_CODE_ONLY.zip` को `domains/lightvala.com/` में अपलोड करें।
2. Extract → destination `public_html` → Overwrite।
3. CDN Flush करें। health और लॉगिन जाँचें; Settings → System में **v0.6.0** दिखे।
4. ZIP delete करें।
(नया `.htaccess` भी वापस पुराना हो जाता है। डेटाबेस restore की ज़रूरत **नहीं** — v0.7.0 ने schema/डेटा बदला ही नहीं।
कभी डेटा restore चाहिए तो वह स्टेप A का बैकअप **नए खाली database** में करें — production database को कभी delete न करें।)

---

## नया Android ऐप (टेस्ट वाला, production release नहीं)
- फ़ाइल: `LIGHTVALA_ANDROID_LIVE_INTERNAL_v0.7.0.apk` — नाम "**लाइटहाउस (लाइव टेस्ट 0.7)**", सर्वर `lightvala.com`।
  यह **debug-signed internal test** APK है; Play Store/production release नहीं।
- पुराने टेस्ट ऐप हटाने की ज़रूरत नहीं (अलग package `com.lightvala.lighthouse.v070test`)।
- फ़ोन पर install → Settings में "Unknown apps" की अनुमति → खोलें → **सर्वर कनेक्शन जाँचें** → ✓ आए तो मोबाइल + PIN/पासवर्ड से लॉगिन।
- **"नया फोन है… एडमिन मंज़ूरी"** दिखे तो यह सही सुरक्षा है (नया install = नया फ़ोन): वेबसाइट पर Admin → **Settings → Devices / फ़ोन मंज़ूरी**
  → उस नाम का अनुरोध **Approve** → फ़ोन पर फिर लॉगिन। Admin अपने खुद के नए फ़ोन का अनुरोध भी वेबसाइट से approve कर सकते हैं।
- ऐप v0.6.0 सर्वर के साथ भी चलता है (हिंदी अंकों वाला PIN ऐप खुद सही कर देता है), इसलिए ZIP से पहले भी टेस्ट कर सकते हैं।

## आख़िर में (बाद में, अलग मंज़ूरी से)
staging.lightvala.com को बंद करना **अभी नहीं** — पहले production v0.7.0 और फ़ोन लॉगिन ठीक चलें।
पूरी सूची: `LIGHTVALA_STAGING_RETIREMENT_PLAN.md` (हर delete से पहले आपकी साफ़ मंज़ूरी)।
