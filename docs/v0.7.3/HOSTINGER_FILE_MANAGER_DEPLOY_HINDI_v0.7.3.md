# Lightvala v0.7.3 — Hostinger File Manager से सीधे public_html में (हिंदी)

**स्थिति:** पैकेज बना और टेस्ट हुआ; **अभी upload नहीं हुआ।** lightvala.com पर अभी **v0.7.0** चल रहा है (आपके public_html_1.zip से मिलान)।

| फ़ाइल | काम |
|---|---|
| `LIGHTVALA_PRODUCTION_DEPLOY_ONLY_v0.7.3.zip` | नया कोड, 104 फ़ाइलें, 258443 bytes |
| SHA-256 | `c0035c447b2b054c026c8898b407210d6b717f0c429e5c073302ce8f71108894` |
| Rollback | `LIGHTVALA_PRODUCTION_DEPLOY_ONLY_v0.7.0.zip` (अभी live वाला कोड; rehearsal में जाँचा) |

**Database में कोई बदलाव नहीं** (schema `005_backup_tracking` वही)। ZIP में `.env`, config, `.user.ini`, बैकअप, मीडिया, staging कुछ नहीं है; कुछ भी delete नहीं करता।
❌ v0.7.2 वाला ZIP अपलोड न करें (उसमें `.user.ini` था और पूरी टेस्ट सूट में 2 टेस्ट fail थे) — v0.7.3 में वह सब शामिल + ठीक है।

## स्टेप
1. **बैकअप:** hPanel → Files → Backups से Files + Database डाउनलोड करें। Admin → Settings → System में सबसे नया ✓🔒 बैकअप दिखे।
2. Windows पर: `certutil -hashfile LIGHTVALA_PRODUCTION_DEPLOY_ONLY_v0.7.3.zip SHA256` → ऊपर वाला नंबर ही आए।
3. File Manager → `domains/lightvala.com/` (public_html के **ऊपर**) → ZIP Upload।
4. ZIP पर right-click → **Extract** → destination **`public_html`** → **Overwrite**। नया `public_html/public_html` या ZIP-नाम वाला फ़ोल्डर न बने।
5. ZIP delete करें। hPanel → Performance → **CDN → Flush cache**।
6. जाँच:
   - `https://lightvala.com/api/v1/health` → `"status":"ok"`, `"upgrade_pending":false`
   - Admin लॉगिन → Settings → System: **v0.7.3**; Security check PASS
   - Settings में **"Android ऐप · अपडेट कंट्रोल"** और **"कार्य संचालन सेटिंग्स"** दिखें
   - मेन्यू में नए पेज: **हिसाब-किताब** (बिल, पैसा मिला, वेंडर बिल/भुगतान, खाते से खाते, लेजर, महीने का नफ़ा-नुकसान, ट्रायल बैलेंस), **मास्टर** (जगह, ग्राहक/वेंडर, सामान, गाड़ी), **बदलाव का रिकॉर्ड** (Audit); Cashbook में **CSV ⬇** और Admin के लिए **उलटें**
   - Manager लॉगिन में Settings/Masters/Audit न दिखें
   - किसी मज़दूर का ledger/cashbook पहले जैसा
7. कुछ भी ✗ → v0.7.0 ZIP उसी तरह Extract (Overwrite) + CDN Flush = वापसी (डेटा पर असर नहीं)।

## Force Update — सावधानी
- नया ऐप **v0.7.3 (build 73)** ही policy मानता है। पुराने ऐप (build 70) policy नहीं पढ़ते।
- ⚠ **टेस्ट APK debug-signed है** और हर CI build की key अलग होती है: v0.7.3 टेस्ट APK पुराने टेस्ट ऐप के ऊपर इंस्टॉल **नहीं** होगा। पहले फ़ोन में बिना भेजा डेटा न हो (Settings में queue खाली) तब पुराना टेस्ट ऐप हटाएँ, नया इंस्टॉल करें, और Admin वेबसाइट पर उस फ़ोन को एक बार फिर मंज़ूरी दें।
- असली Force Update (पुराने ऐप के ऊपर नया ऐप) के लिए **आपकी स्थायी release signing key** चाहिए (GitHub Secret में) — उसके बिना यह BLOCKED है।
- **Force Update तब तक चालू न करें** जब तक नया बिल्ड (74+) आपके आधिकारिक लिंक (lightvala.com या Play Store `com.lightvala.lighthouse`) पर न हो और आपने उसे फ़ोन पर टेस्ट न किया हो। सर्वर बिना "टेस्ट किया" पुष्टि के Force सेव नहीं करता।
- इंटरनेट न होने, सर्वर व्यस्त (503) या गलत लिंक होने पर ऐप **किसी को लॉक नहीं करता**।
- Policy हर फर्म की अपनी है; एक फर्म का Admin दूसरी फर्म को नहीं बदल सकता।

## DB auto-upgrade
हर Admin लॉगिन पर सिर्फ़ **जाँच** होती है (कोई DDL नहीं)। कोई नई migration आए तो Hostinger का मौजूदा Cron runner ही encrypted backup + lock के बाद उसे **एक बार** चलाता है। इस release में कोई migration नहीं है।
