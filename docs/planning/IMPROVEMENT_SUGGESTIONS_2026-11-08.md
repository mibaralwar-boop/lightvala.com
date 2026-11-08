# सुधार और कमी वाले फ़ीचर: सुझाव (8 नवंबर 2026)

**आधार:**
- `main` पर `85bd561`।
- Production पर v0.6.0 (`c3691b2`) चल रहा है।
- Owner के नए commits (media hardening, staff filters, dashboard shortcuts) `main` में हैं, पर **अभी deploy नहीं हुए**।

**इस सूची से अलग:**
- `docs/audit/FEATURE_MATRIX.md` और `docs/planning/MASTER_ROADMAP.md` में पहले से लिखे बड़े काम (quotes/invoice, QR equipment, native app) यहाँ दोहराए नहीं गए।
- यह सूची **रोज़ के काम और सुरक्षा** से जुड़ी व्यावहारिक कमियों पर है।

**हर सुझाव की स्थिति कोड से जाँची गई है:**
- `MISSING` = कोड में नहीं।
- `PARTIAL` = backend है, UI नहीं; या UI है, जाँच नहीं।
- `CONFIG` = कोड तैयार है, बस सेटिंग चाहिए।

## P0: तुरंत (सुरक्षा / डेटा)
| # | सुझाव | स्थिति | क्यों ज़रूरी | काम |
|---|---|---|---|---|
| 1 | **Owner के नए commits को staging → production deploy** | पहले से तैयार; local tests पास (MariaDB 116/116, PostgreSQL 115+1 skip, Apache 55/55, browser 22/22 + 21/21, usability 15/15) | Media upload की सुरक्षा कमियाँ (LV-03…LV-18) production में अभी खुली हैं | छोटा: वही deploy process |
| 2 | **Offsite backup चालू करना** | CONFIG | अभी सारे backups उसी Hostinger account पर हैं; account बंद या hack हुआ तो सब जाएगा | Owner: Backblaze B2 / Cloudflare R2 bucket + keys (secure settings में, chat में नहीं) |
| 3 | **"पासवर्ड भूल गए" का रास्ता** | MISSING | अकेला Admin password भूल जाए तो फ़र्म बंद। अभी सिर्फ़ platform operator reset कर सकता है | मध्यम: Admin के लिए दूसरा Admin, या operator से सत्यापित reset + audit |
| 4 | **Uptime / error alert** | MISSING | Site बंद हो तो किसी को पता नहीं चलता | छोटा: बाहरी uptime monitor (`/api/v1/health`); PHP fatal error पर Admin notification |
| 5 | **Login rate limit की जाँच** | जाँच बाकी | Production test में बार-बार login के बाद wizard वाला step दो बार रुका | छोटा: log पढ़कर पक्का करना; ज़रूरत हो तो लिमिट और error message साफ़ करना |
| 6 | **GitHub Actions secrets / environments** | CONFIG (owner) | Deploy अभी सिर्फ़ इस सत्र से होता है | Owner: GitHub Settings → Environments (`staging`, `production` + reviewer), secret `HOSTINGER_API_TOKEN` |

## P1: रोज़ के काम में सबसे ज़्यादा फ़र्क
| # | सुझाव | स्थिति | फ़ायदा |
|---|---|---|---|
| 7 | **Labour की मज़दूरी पर्ची (salary slip) print/PDF और WhatsApp share** | MISSING (UI में print/pdf नहीं) | मज़दूर से झगड़ा कम; हिसाब साफ़ |
| 8 | **रिपोर्ट export (CSV/Excel)**: हाज़िरी, मज़दूरी, कैशबुक, स्टॉक | PARTIAL (staff CSV import है, export नहीं) | CA / हिसाब के लिए |
| 9 | **Audit log का Admin पेज** | PARTIAL (API `/admin/audit` है, पूरा पेज और filter नहीं) | किसने क्या बदला, साफ़ दिखे |
| 10 | **ग्राहक (client) और बकाया पैसा** | PARTIAL (`parties` + ledger API है, अलग "ग्राहक" स्क्रीन नहीं) | किसका कितना बाकी है, एक जगह |
| 11 | **Event/booking कैलेंडर में बुकिंग बनाना-बदलना** | PARTIAL (`/events` API, कैलेंडर view) | एक तारीख पर double booking से बचाव |
| 12 | **छुट्टी / overtime / half-day** | MISSING (overtime का कोड नहीं) | शादी के सीज़न में रात की ड्यूटी का सही हिसाब |
| 13 | **WhatsApp/SMS सूचना** (हाज़िरी मंज़ूर, एडवांस मंज़ूर, बुकिंग याद) | MISSING (provider नहीं जुड़ा) | मज़दूर बिना app के भी जुड़े रहें; provider और खर्च owner तय करें |

## P2: अनुभव और भरोसा
| # | सुझाव | स्थिति |
|---|---|---|
| 14 | **Web को PWA बनाना** (manifest, home-screen icon, कमज़ोर नेटवर्क पर पेज खुले) | MISSING (`manifest.json` / service worker नहीं) |
| 15 | **Dark mode / बड़े अक्षर** (कम पढ़े-लिखे या कम रोशनी में) | MISSING |
| 16 | **Admin dashboard पर "आज की कमियाँ" सूची** (हाज़िरी बाकी, फ़ोन बदलने के अनुरोध, एडवांस) | PARTIAL (tiles अब link हैं: owner commit) |
| 17 | **GST invoice** (अगर फ़र्म GST में है) | MISSING; owner / CA की नीति चाहिए |
| 18 | **Monthly P&L का चार्ट** | PARTIAL (`/finance` month P&L API है) |

## Android app
| # | सुझाव | स्थिति |
|---|---|---|
| 19 | **असली फ़ोन पर जाँच D3–D14** (GPS screen-off, कैमरा, आवाज़ रिपोर्ट, फ़ोन बदलना) | **NOT RUN**: असली फ़ोन चाहिए |
| 20 | **Signed release APK** | BLOCKED: owner की signing key (chat में नहीं) |
| 21 | PR #2 (native screens) का review और merge | अलग PR में लंबित |

## ज़रूरी फ़ाइलें जो नहीं हैं
| फ़ाइल | काम |
|---|---|
| `public_html/manifest.webmanifest` + icons | PWA (#14) |
| `docs/OPERATIONS_RUNBOOK.md` (हिंदी) | Site बंद हो, backup से वापस लाना हो, password भूल जाएँ: क्या करें |
| `docs/PRIVACY_POLICY.md` / Terms | Play Store और labour डेटा (फ़ोन, GPS, फ़ोटो) के लिए ज़रूरी |
| `.github/workflows/ci.yml` (हर push पर tests) | अभी workflows release / usability के लिए हैं |
| `CHANGELOG.md` | हर version में क्या बदला, एक जगह |

## मेरी सिफ़ारिश: अगला क्रम
1. **#1** owner commits deploy (staging → production, वही सुरक्षित तरीका)।
2. **#2** offsite backup: आपके keys मिलते ही।
3. **#3 + #4**: password reset का रास्ता + uptime alert।
4. **#7 + #8**: मज़दूरी पर्ची और export (रोज़ सबसे ज़्यादा काम आएँगे)।
5. फिर #9–#13, owner के फ़ैसलों के हिसाब से (overtime का नियम, WhatsApp provider)।
