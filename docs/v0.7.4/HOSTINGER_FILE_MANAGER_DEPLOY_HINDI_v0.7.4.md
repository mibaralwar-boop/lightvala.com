# Lightvala v0.7.4 — public_html में सीधे अपलोड (हिंदी)

**अभी live:** v0.7.3 (9 नवंबर 2026, 09:45 IST की read-only जाँच: `app.js?v=e6206a0c0a34`)। **v0.7.4 अभी upload नहीं हुआ।**

| फ़ाइल | काम |
|---|---|
| `LIGHTVALA_PRODUCTION_DEPLOY_ONLY_v0.7.4.zip` | 104 फ़ाइलें, 261359 bytes, SHA-256 `25f0fd4ee155f3cfd13e0e25abe849610223c03042a49993c73ea2e26ea0220b` |
| Rollback | `LIGHTVALA_ROLLBACK_v0.7.3_CURRENT_LIVE.zip` (SHA-256 `c0035c447b2b054c026c8898b407210d6b717f0c429e5c073302ce8f71108894`) — अभी चल रहा कोड |

v0.7.3 से सिर्फ़ **6 फ़ाइलें** बदलती हैं: `index.html`, `app.js`, `app.css`, `app/release.json`, `app/src/App.php`, `app/src/Auth/AuthService.php`।
Database में कोई बदलाव नहीं (schema `005_backup_tracking`)। `.env`, config, बैकअप, फ़ोटो, staging को ZIP नहीं छूती; कुछ delete नहीं करती।

## स्टेप
1. hPanel → Files → Backups से Files + Database डाउनलोड करें।
2. `certutil -hashfile LIGHTVALA_PRODUCTION_DEPLOY_ONLY_v0.7.4.zip SHA256` → ऊपर वाला नंबर।
3. File Manager → `domains/lightvala.com/` (public_html के ऊपर) → Upload।
4. ZIP पर right-click → Extract → destination **`public_html`** → **Overwrite**। ZIP delete करें।
5. hPanel → Performance → CDN → **Flush cache**। ब्राउज़र में एक बार Hard refresh।
6. जाँच: health ok · Admin → Settings → System में **v0.7.4** · किसी लेबर का "सभी जगह से लॉगआउट" बटन दबाएँ → **वेबसाइट के अंदर** सुंदर पुष्टि-खिड़की खुले (ब्राउज़र का पुराना popup नहीं); "रद्द करें" दबाने पर कुछ न हो।
7. ✗ हो तो rollback ZIP उसी तरह Extract (Overwrite) + CDN Flush।

## इस बार नया
- ब्राउज़र के पुराने `confirm/prompt` popup हटे → हिंदी/English में अपनी पुष्टि-खिड़की (रद्द करें पहले चुना, Esc = रद्द, पैसे/हटाने वाले काम पर साफ़ विवरण)।
- एक ही सूचना (toast) दिखती है, ऊपर-ऊपर ढेर नहीं लगता।
- बटन दबाने के बाद काम पूरा होने तक बंद रहता है — डबल-टैप से दो बार एंट्री नहीं।
- फ़ोन पर बड़ी टेबल कार्ड के अंदर खिसकती है, पेज बाहर नहीं फैलता; 44px बटन; कम-एनिमेशन सेटिंग का सम्मान।
- Dashboard पर हिसाब-किताब / कैशबुक / स्टॉक के shortcut (जिसे अनुमति है उसी को)।
- **सभी जगह से लॉगआउट** (Admin, किसी भी स्टाफ/लेबर के लिए) और **बाकी सब जगह से लॉगआउट** (खुद के लिए, PIN बदलें पेज पर)। फ़ोन की मंज़ूरी बनी रहती है।
