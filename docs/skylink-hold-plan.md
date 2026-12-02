# SkyLink Hold and Pay Later: Implementation Plan

Status as of 2026-12-02: **The basic hold is on `main` (9 November, `9a7bc557`). Phases 1-5 are on `main`. Phase 6, the staging checks and launch, is still to do.**

## What we are building

SkyLink has no hold endpoint and forbids reserving before payment. So the hold is ours: we save the booking for 24 hours, send SkyLink nothing, and confirm the fare when the customer comes back to pay. The seat and price are never guaranteed, and every page and email says so.

| Step | What should happen | Today | Completed in |
|---|---|---|---|
| 1. Checkout | "Hold and pay later" sits beside the pay button | Works, but is offered however soon the flight leaves | Phase 3 |
| 2. Save | Booking, travellers and fare token saved for 24 hours | Works, but choosing hold again restarts the 24 hours | Phase 3 |
| 3. Emails | Confirmation with a payment link, and one reminder about 3 hours before the deadline | Built. Needs checking on staging | Phase 6 |
| 4. Coming back | The fare is re-priced with the token, or the same fare is found again if the token expired | Can pick a different fare on the same flight. Can give up on slow searches | Phases 1 and 5 |
| 5. Price check | Same price: pay. Higher: accept or go back. Lower: pay less. Fare gone: show another, or stop | Same and higher work | Phases 2 and 4 |
| 6. After payment | Price checked once more, then reserved with SkyLink | Works, but can also pick a different fare | Phase 1 |
| 7. No payment | Booking closes by itself | Built. Needs checking on staging | Phase 6 |

## Problems this fixes

| # | Problem | Where | Phase |
|---|---|---|---|
| 1 | An expired token is replaced by the **cheapest** fare on the same flight and cabin, ignoring bags and refund rules. On 2 December, 6-9% of SkyLink offers had a cheaper version with different ones | `FlightPlatformHold::reconfirm()`, `FlightMatch::key()` | 1 |
| 2 | The deadline is always 24 hours away, even for a flight leaving in 10 | `FlightPlatformHold::payLaterUntil()` | 3 |
| 3 | If the fare falls, the customer still pays the old price | `SkylinkFareRefresh::adopt()` | 4 |
| 4 | Choosing hold again restarts the 24 hours, and a corrected email address never gets the link | `FlightBookingController::_placePayLaterHold()` | 3 |
| 5 | If finding the fare again takes over 20 seconds, the customer is told it couldn't be confirmed. The results page retries slow searches, but this doesn't | `FlightPlatformHold::reconfirm()` | 5 |

Problems 1 and 5 also affect ordinary SkyLink checkouts and TravelFlex bookings, because they share the same code.

## Decisions

| Topic | Decision | Source |
|---|---|---|
| Hold length | 24 hours. TravelFlex keeps 72 | Agreed 2026-11-09 |
| Who gets it | Public customers and companies | Agreed 2026-11-09 |
| Higher price | Show it, then accept or go back | Agreed 2026-11-09 |
| Exact fare gone, another on the same flight available | Show its price, bags and refund rules, then accept or go back. Never swap silently | Agreed 2026-12-02 |
| Close to departure | No hold within 48 hours of departure | Agreed 2026-12-02 |
| Lower price | The customer gets the saving | Agreed 2026-12-02 |
| Extending | Not allowed. One 24-hour hold per booking | Agreed 2026-12-02 |
| Re-checking prices during the hold | Not yet. Revisit once we know how many people use holds | Agreed 2026-12-02 |
| How to pay | Card, plus the wallet for companies. No bank transfer | Agreed 2026-12-02 |
| What counts as the same fare | Same flights, cabin, checked bags, cabin bags, refundable or not, changes allowed or not, and fare brand when both have one | Proposed |
| Which other fare to offer | The cheapest with bags and rules at least as good, otherwise the cheapest | Proposed |
| TravelFlex | Same exact-fare rule, but no alternative fare and no price drop, because the down payment was approved on one fare and one price | Proposed |
| Staff bookings within 48 hours | Staff can still email a payment link. It lasts 2 hours, and isn't offered within 6 hours of departure | Agreed 2026-12-02 |

The staff question matters because the admin books SkyLink flights **only** through this hold. Applying the 48-hour rule there would stop staff booking any SkyLink flight leaving within two days.

## Principles

1. **Never swap silently.** The customer gets the fare they chose, or agrees to a different one on screen.
2. **Nothing is charged until the fare is confirmed.**
3. **After payment, the fare and price never change by themselves.** Anything that doesn't match goes to support.
4. **Nothing is sent to SkyLink's reserve before payment.** Their terms forbid it.
5. **One engine.** Public, company and staff holds use the same classes.
6. **TravelNext is untouched.** It has a real airline hold.

---

## Phase 1: Never swap the fare

**Built 2026-12-02.** Checked against saved live searches (432 fares): the old matching gave a different fare 28 times, 19 of them losing the refund. The new matching gave none, and always found the right one.

**Goal:** a customer can no longer be moved to a different fare without knowing. This ships alone because it is the only problem that can give someone the wrong ticket.

**Build:**
- **Fare brand:** `SkylinkFlightService::mapSearchResult()` also keeps `fare_rules.branded_fare` as `fareBrand`.
- **Fare comparison:** a new `App\Support\FareConditions` reads bags, refundability, changes and brand from a mapped flight and compares two of them.
    - Bag wording is normalised, because SkyLink sends both `1 PC` and `1P`.
    - Bookings saved before this phase have no brand, so brand counts only when both fares have one.
    - If the customer was shown no change policy, any fare that doesn't rule changes out will do.
    - Penalty amounts are ignored, because they move with the exchange rate.
- **Finding the fare again:** `reconfirm()` keeps only offers with the same flights **and** the same conditions, then takes the cheapest of those. `FlightMatch::key()` does not change, because the results page uses it to remove duplicates.
- **No match:** a new `fare_differs` reason. Until Phase 2 the customer sees "This fare is no longer available", and nothing is charged.
- **After payment:** `_completeSkylinkReservation()` treats `fare_differs` like any other failure. Nothing is reserved, and support is alerted to rebook or refund.

**Tests:**
- A refundable fare with bags is never replaced by a cheaper one without.
- The same fare at a lower price is still found when a worse, cheaper fare is listed first.
- `1 PC` and `1P` match. A booking saved without a brand still matches.
- After payment, a different fare is not reserved and support is alerted.
- TravelFlex refuses a different fare.

**Done when:** the tests pass, and comparing saved live searches finds no offer matched to one with different conditions.

**Deploy:** no migration.

## Phase 2: Offer the other fare

**Built 2026-12-02.** Checked in Chrome on desktop and at 390px with a stand-in for SkyLink, through to the payment page. The heading is "Your fare is no longer available", because we can't tell whether it sold out or was withdrawn.

**Built alongside it: better fares on the results page.** The page shows one card per flight, at the cheapest fare, so refundable fares were hidden behind cheaper ones. Each card now lists the dearer fares on that flight that give more bags, a refund or changes, with their own Book now and TravelFlex buttons. This applies to searches run in parallel and to fares added after the first page. A first page filled by the loading page still shows every fare as its own card, as before.

**Goal:** when the exact fare has gone but the flight hasn't, the customer can choose instead of starting again.

**Build:**
- `reconfirm()` returns the chosen alternative with `fare_differs`, already re-priced so the amount shown is real.
- The existing price change page (`flights.price-change`) gains a second version, "Your fare is no longer available":
    - Both fares side by side: price, checked bags, cabin bag, refunds and changes.
    - Anything worse is marked clearly.
    - Two buttons: "Continue with this fare" and "Go back to results".
- Accepting re-prices it once more. If it rose again, the customer is asked again.
- Once accepted, the booking takes the new fare's price, bags, rules and token, so the confirmation email, e-ticket and admin page show the right conditions. Today only the price and token are updated.
- The old and new fares are logged on the booking.
- The alternative stays on the server, so the browser can't change it.

**Tests:**
- The page shows both fares and charges nothing.
- Accepting updates the price **and** the conditions, including in the email and admin.
- Going back leaves the held booking unchanged.
- Another visitor can't see or accept it.
- It works for a public booking, a company card payment and a company wallet payment.
- TravelFlex never reaches this page.

**Done when:** the flow works in Chrome on desktop and at 390px wide, with SkyLink's responses faked for the missing fare.

**Deploy:** no migration. Needs Phase 1.

## Phase 3: Hold rules

**Built 2026-12-02.** The website was checked in Chrome on both sides of the 48-hour limit, with a stand-in for SkyLink. The admin page is covered by automated tests only.

**Goal:** holds are offered only when they make sense, and last once.

**Build:**
- **48-hour rule:** `offersPayLater()` also checks the first departure, using the new setting `FLIGHTS_PAY_LATER_MIN_HOURS_BEFORE_DEPARTURE` (48). The booking page, the checkout and the admin all call this method, so the rule lives in one place.
    - Departure times are local to the airport and have no reliable time zone. They are read as Lagos time, which is close enough for a 48-hour rule.
    - If the departure time can't be read, no hold is offered.
- **Button hidden, reason given:** inside 48 hours the checkout says "This flight leaves too soon to hold". If the limit passes while the form is open, the customer lands on the payment page with the same message.
- **One hold:** choosing hold again keeps the original deadline and says when it closes. Changed traveller details are still saved, and the link is sent again only if the email address changed. A hold that has run out can't be renewed: the customer searches again.
- **Staff bookings:** the admin follows the staff rule above, and gives the real reason when a fare can't be saved. It currently blames a WebFare every time.

**Tests:**
- Offered at 49 hours, not at 47. Not offered without a departure time.
- A forged request inside 48 hours doesn't create a hold.
- Holding twice leaves one booking, one email and one deadline.
- Staff bookings follow the agreed rule.
- Existing holds keep their deadlines after the deploy.

**Done when:** both sides of the limit have been checked in Chrome, on the website and in the admin.

**Deploy:** no migration. One new setting, with a safe default.

## Phase 4: Pass on price drops

**Built 2026-12-02.** Checked in a browser on desktop and at 390px with a stand-in for SkyLink. The gateway and receipt amounts are covered by automated tests with SeerBit faked, so the SeerBit test payment below moves to Phase 6.

**Built alongside it: payments on an old payment page.** A new amount needs a new payment reference, and a booking only remembered its latest. A customer who then paid in a tab opened earlier was told "Payment record not found", and nobody at TravelWheel knew. Replaced references are now kept. A payment on one alerts support, stops the booking taking another payment, and reserves nothing. This already applied to price rises and other fares, and covers every flight paid by SeerBit.

**Goal:** a customer whose fare fell pays the lower price.

**Build:**
- Before payment only, `SkylinkFareRefresh::refresh()` moves the booking to the lower fare when it falls by more than ₦50. Extras stay as they were.
- The customer sees the new total before they pay: the payment page reloads with "Good news: the fare has dropped", and they press Pay again. They are never sent to the gateway with an amount they haven't seen.
- The wallet is debited the lower amount.
- After payment the total never changes, even if the fare falls again. The supplier cost is still recorded, so the margin stays right in reports.
- This applies to every SkyLink checkout, not only holds.

**Tests:**
- A drop lowers the total, keeps extras and shows the note.
- ₦50 or less changes nothing.
- A drop after payment doesn't change the amount paid.
- A card payment already started at the old amount isn't reused at the new one.
- TravelFlex totals and plans don't change.

**Done when:** the total matches on the payment page, at the gateway and on the receipt in a SeerBit test payment.

**Deploy:** no migration.

## Phase 5: Slow re-checks

**Built 2026-12-02.** Checked in a browser against live SkyLink search and pricing, with a stand-in for the payment gateway: a LOS-CDG return hold with a dead token reached payment, and with our search limit cut to 3 seconds the page retried three times by itself and then went on. TravelFlex deposits still show the "try again" message after a slow search. Trying again is usually quick.

**Goal:** a slow search no longer looks like a missing fare.

SkyLink keeps searching after we stop waiting, then remembers the answer, so asking again a few seconds later is usually fast. The results page already relies on this.

**Build:**
- `reconfirm()` reports a timeout as `still_searching`, separate from a real failure.
- Pressing Pay then shows "We're confirming your fare with the airline" and retries by itself, up to 4 times as the results page does. After that, the current "please try again" message appears.
- Only the last attempt counts towards SkyLink's automatic cut-off.
- Each attempt stays within the 20-second limit, because the host closes requests at about 30.
- After payment, a timeout gets one retry. If that fails too, support is alerted as today.

**Tests:**
- Timeout then success continues to payment.
- Four timeouts end in the try-again message with nothing charged.
- Early timeouts don't count towards the cut-off.
- Pressing Pay twice still starts only one payment.

**Done when:** a return-trip hold with an expired token reaches payment in Chrome against live SkyLink. This uses search and pricing only.

**Deploy:** no migration.

## Phase 6: Staging check and launch

**Goal:** all seven steps proven with real emails, the real schedule and a test payment.

**First, on staging:**
1. The 9 November migration has run (`2026_11_09_010000_add_pay_later_hold_to_flight_bookings`).
2. The scheduler runs every minute. It has been broken on staging before. Without it there are no reminders, and holds don't close by themselves. Payment is still refused after the deadline.
3. Outgoing email works.
4. SkyLink is in test mode. If it isn't, stop: `reserve` creates a live booking that must be paid for.

**Then run these:**

| # | Check | Expected |
|---|---|---|
| 1 | Hold a fare, pay from the email link on another device | Paid, reserved, confirmation email |
| 2 | Hold a fare and leave it, with a short hold set on staging | One reminder, then it closes |
| 3 | Open the link after it closes | Told it expired, nothing charged |
| 4 | Pay after the token has expired | The same fare is found, or another is offered |
| 5 | Company hold paid by wallet | Right amount debited |
| 6 | Staff hold from the admin | Customer gets the link and can pay |
| 7 | Flight leaving within 48 hours | No hold offered |
| 8 | Pay after the fare has dropped, with a SeerBit test payment | The lower amount on the payment page, at SeerBit and on the receipt |

**Launch:**
- Run the migration if it hasn't run, and confirm the scheduler on production.
- `FLIGHTS_PAY_LATER_ENABLED=false` turns the button off at once. Existing holds can still be paid.

**After two weeks, look at:**
- How many holds were made, paid, and left to close.
- How often the price had changed, and which way.
- How often the exact fare had gone.

These decide whether to re-check prices during the hold, and whether 24 hours is the right length.

---

## Not in this plan

- **A real seat hold.** Only SkyLink can provide that, and they have said there is no such endpoint.
- **Price checks and alerts during the hold**, and **bank transfer for held fares.** Both decided against for now.
- **Issuing tickets.** SkyLink still hasn't said how ticket numbers reach us, so staff enter them by hand after step 6. This affects paid holds like every other SkyLink booking.
- **SkyLink's fee mismatch.** On some airlines, pricing adds a different fixed fee from search. Held fares store the pricing amount, so a re-price with the token isn't affected. A fare found again by a fresh search is re-priced too, so it compares like with like.

## Order

Phase 1 goes first and can ship alone. Phase 2 needs it. Phases 3, 4 and 5 don't depend on each other. Phase 6 comes last, though its four staging checks can start today.
