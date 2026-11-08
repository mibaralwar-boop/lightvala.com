# Current feature and evidence matrix

| Area | Web/backend | Native Android | Evidence / remaining work |
|---|---|---|---|
| Automatic role login / firm isolation | IMPLEMENTED; backend TESTED | IMPLEMENTED; separate PR #2 | Same production backend; no role picker; device checks pending |
| Admin staff/daily approvals | IMPLEMENTED; backend TESTED | PARTIAL; latest PR #2 adds native Admin/staff/device screens | Do not describe old Manager-only source as latest Android state |
| Cashbook / payroll / advances | IMPLEMENTED core; backend TESTED | PARTIAL; latest native views do not complete all postings/payroll | Existing paise journal preserved |
| Aggregate stock custody | IMPLEMENTED core; backend TESTED | PARTIAL | Serialized QR assets, maintenance/reservation not completed |
| Media hardening | IMPLEMENTED in this patch; CI results linked separately | Uses same API contract; exact chunks required for video | Phone camera/permissions pending |
| Labour five actions, voice, GPS | Web constraints documented; backend TESTED | IMPLEMENTED/PARTIAL; physical acceptance BLOCKED | Source/mock tests do not establish screen-off GPS behavior |
| Driver trips and own-state restore | Existing backend; optional additive Duty.php change in PR #2 | PARTIAL | Separate reviewed backend dependency, drop/custody acceptance pending |
| Upload quotas / operator throttle / strict paths | IMPLEMENTED in this patch | API consumers inherit server checks | HardeningTest |
| Quotes/CRM/orders/invoice/refund UI | MISSING/PARTIAL | MISSING/PARTIAL | Roadmap, not fake controls |
| Privacy export/deletion/retention policies | PARTIAL / decisions pending | PARTIAL | No automatic erasure of historical records |
| Paid SaaS / provider webhooks | NOT IN THIS RELEASE | NOT IN THIS RELEASE | Requires explicit business/provider decisions |
| Full signed production app | Not applicable | BLOCKED | Owner signing key and real-device evidence |
| This patch deployed on lightvala.com | BLOCKED | Not an APK release | No authenticated hosting channel in this session |

Status applies to identified source and tests, not assumed live feature availability. Existing recorded web release is v0.6.0; live file SHA and schema cannot be refreshed here.
