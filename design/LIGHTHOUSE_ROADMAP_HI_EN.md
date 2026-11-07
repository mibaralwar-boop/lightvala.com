# LIGHTHOUSE — पूरा विकास रोडमैप | Complete Development Roadmap
**हिंदी मुख्य, English secondary | 6 नवंबर 2026**

## 1. शुरू कैसे करें? | Quick start

1. `LIGHTHOUSE_MASTER_BUILD_PROMPT.md` को **Claude AI / अन्य Coding AI** में Prompt के रूप में डालें या file upload करें।
2. `LIGHTHOUSE_FRONTEND_DESIGN.html` अपलोड करें। इसे browser में खोलने पर लेबर, मैनेजर, ड्राइवर और एडमिन की **18 उदाहरण स्क्रीनें** दिखाई देंगी। इस HTML में नमूना डेटा है; यह असली ऐप नहीं है।
3. अपना मौजूदा **Backend ZIP / repository / database schema**, और अगर है तो मौजूदा **Flutter/mobile app source**, उसी AI workspace में अपलोड करें। `.env` secrets/passwords upload न करें; सुरक्षित config template दें।
4. AI को यह संदेश भेजें: **“Attached MASTER PROMPT को पूरे प्रोजेक्ट का implementation contract मानकर frontend design और existing backend का audit करो। Existing data सुरक्षित रखते हुए सभी phases का actual code, migrations, role-based API, Hindi/English mobile UI, tests और documented setup तैयार करो। किसी भी अधूरे feature को complete मत बताना। Production पर deploy करने से पहले मेरी अनुमति लेना।”**
5. अगर backend/app source अपलोड नहीं हुआ है तो AI को साफ लिखना होगा कि किन फाइलों की कमी है; अनुमान लगाकर existing integration complete नहीं कह सकेगा।

## 2. ऐप के 4 आसान अनुभव | Four user experiences

| User | हिंदी में क्या दिखेगा | English |
|---|---|---|
| लेबर / Worker | मेरी हाज़िरी, आज का काम, कैलेंडर, पिछला काम, आगे की ड्यूटी, कुल मजदूरी, मिला पैसा, बकाया, एडवांस; माइक | Self-service attendance, work calendar, earned/paid/due and advances, voice reports |
| मैनेजर / Manager | टीम, साइट, हाज़िरी जाँच, एक संयुक्त work approval, सामग्री/फोटो/समस्या, कई साइट वाला कैलेंडर | Site operations, approvals, workforce and material review |
| ड्राइवर / Driver | गाड़ी, रूट/स्टॉप, किस लेबर को बैठाया/छोड़ा, डीजल, सामान, ड्यूटी के समय GPS | Vehicle, pickup/drop, trips, fuel, duty-only telemetry |
| एडमिन / Admin | इवेंट/शिफ्ट शेड्यूल, हर साइट, मजदूरी और पेमेंट, एडवांस, कैशबुक, स्टॉक, GPS, ऑडिट, रिपोर्ट | Full event operations, finance and audit |

**ध्यान दें:** ड्राइवर अलग auth सिस्टम नहीं; Manager account में Driver/Transport permission bundle और आसान Driver screen होगी। Worker बिना स्मार्टफोन भी Manager/Driver assisted attendance में शामिल रहेगा।

## 3. विकास के चरण | Build order

| चरण | काम | पूरा मानने का प्रमाण |
|---|---|---|
| Phase 0 | Existing frontend, backend, DB, APIs, roles, backups का audit | फाइल सूची, gaps, safe migration plan |
| Phase 1 | Hindi/English UI, login, permissions, app navigation | असली backend से connected role dashboards |
| Phase 2 | 1-day/multi-day event, multi-site/day, shifts, calendars | खाली तारीख blank और overlapping jobs सही |
| Phase 3 | लेबर, one-day worker, no-phone proxy attendance, On/Off Duty | वास्तविक attendance flow और Off Duty GPS बंद |
| Phase 4 | मजदूरी, advance, payments, cashbook, daily/date allocation | ₹1,000 − ₹300 advance − ₹500 payment = ₹200 बाकी; duplicate नहीं |
| Phase 5 | Driver pickup, vehicle, fuel, warehouse/site stock | गाड़ी, सामान और हाज़िरी अलग-अलग verify |
| Phase 6 | Hindi/Alwar speech, auto prefill, combined suggestions, approvals | 3 समान रिपोर्ट → 1 combined approval; conflict alert |
| Phase 7 | Smart event autopilot, missing materials, ready score, reports | Admin को activity, approvals और problems साफ |
| Phase 8 | Offline sync, security, real-device tests, deployment package | Test matrix + rollback + owner permission before live release |

## 4. ऐप का काम कैसे चलेगा? | Typical end-to-end flow

1. **एडमिन** रॉयल गार्डन का इवेंट बनाएगा, 6–7 नवंबर, दो साइट/शिफ्ट और 20 लाइट का काम तय करेगा।
2. **शेड्यूलिंग** Workers, Manager, Driver और vehicle को तारीख/शिफ्ट में जोड़ेगी। Worker calendar में केवल उसका काम दिखेगा; बिना काम वाले दिन blank होंगे।
3. **ड्राइवर** On Duty करेगा तो उसके अपने फोन का GPS सक्रिय होगा; 5 workers pickup/drop रिकॉर्ड होंगे। ड्राइवर की लोकेशन workers की लोकेशन नहीं मानी जाएगी।
4. **बिना फोन वाला मजदूर** Manager द्वारा फोटो/ID देखकर attendance *request* दर्ज करवाएगा। Authorized verification के बाद हाज़िरी/मजदूरी बनेगी।
5. **लेबर बोलेगा** “बीस पार की लाइट लग गी”; AI आज की साइट, assigned work और सामान से prefill कर काम की सुझाव एंट्री बनाएगा।
6. **तीन समान रिपोर्ट** आने पर मैनेजर को एक combined entry मिलेगी; “20,20,18” जैसे विरोध पर confirmation जरूरी होगी।
7. **मजदूरी** approved attendance/rate से जुड़ेगी। Payment किसी तारीख को allocate होने पर उस तारीख का रंग और pending amount अपने आप बदलेगा।
8. **ऑफ ड्यूटी** करते ही GPS collection पूर्ण बंद होगा। Admin status देख सकता है लेकिन off-duty live location नहीं।
9. **Daily Closing** audit-संगत रिपोर्ट देगी: verified workers, progress, stock discrepancy, actual posted expenses, payable wages और pending approvals।

## 5. जरूरी वित्तीय नियम | Finance invariants

- `बाकी मजदूरी = मंजूर कुल कमाई − वेतन भुगतान − मजदूरी पर समायोजित एडवांस − स्वीकृत अन्य कटौती`।
- `अभी समायोजन के बाद देय = बाकी मजदूरी − बचा हुआ (अभी तक समायोजित नहीं) एडवांस`।
- एडवांस **दिए जाने पर** cash/bank से एक बार निकलेगा। बाद में मजदूरी से समायोजित होने पर **दोबारा cash outflow नहीं** बनेगा।
- यदि 6 दिन की मंज़ूर मजदूरी ₹800 प्रतिदिन = ₹4,800; 3 तारीखों के ₹2,400 settle हैं, तो उन तारीखों को हरा, बाकी 3 को नारंगी; date-wise allocation जरूरी है।
- पैसे की स्थिति: पूरा भुगतान = हरा, कुछ = पीला, मंजूर कमाई का बकाया = नारंगी, मंज़ूरी बाकी = अलग pending, काम न किया = blank।
- Labour की आवाज़ से सीधे भुगतान, हाज़िरी, physical stock या खर्च **final/post नहीं होंगे**। Authorized Manager/Admin approval और transaction audit ज़रूरी है।

## 6. तकनीकी और सुरक्षा नियम | Engineering essentials

- Existing backend + database reuse; secure migrations; frontend real APIs; backend-enforced role/site/tenant authorization.
- On Duty location only with consent/permission. Off Duty: no background location, no hidden geofence, no GPS uploads. Internet बंद तो last sync/last seen का सच दिखाएँ।
- Voice transcription अलग service adapter; Hindi/Rajasthani aliases; uncertain venue पर एक ही clarifying question. LLM का जवाब business ledger की authority नहीं होगा।
- Offline drafts को idempotency key से sync करें; offline payment को server confirmation तक `Posted` न दिखाएँ।
- Real-device Android voice/location, Finance math tests, API permissions, database migration, image upload, offline recovery, UI tests और security checks report करें।
- Final APK/AAB केवल तभी दें जब वास्तव में build हुआ हो; production deployment का owner approval अलग लें।

## 7. आप क्या upload करेंगे? | Input checklist

- [ ] `LIGHTHOUSE_MASTER_BUILD_PROMPT.md`
- [ ] `LIGHTHOUSE_FRONTEND_DESIGN.html`
- [ ] Existing backend code ZIP or repository export
- [ ] Existing DB schema/migration and sample **anonymized** data (if available)
- [ ] Existing mobile app source (if available)
- [ ] Official logo/branding (optional)
- [ ] API documentation and environment variable **names only**, not secret values (optional)

## 8. Final deliverables from Coding AI

Working integrated source, DB migrations, verified APIs, Hindi/English translations, attendance and wage ledger, duty/privacy GPS, manager/admin approvals, driver/inventory/cashbook, tests, setup/deployment/rollback documentation, actual builds where feasible and a transparent **Implemented / Verified / Not run / Blocked** report.

**स्पष्ट स्थिति:** इस पैकेज में **development instructions और visual reference** तैयार हैं। आपका actual backend अभी इस conversation में उपलब्ध नहीं है, इसलिए real application integration, builds और tests अभी पूरे नहीं हुए हैं। वे Coding AI में आपके code upload करने और implementation के बाद होंगे।
