# Stripe Dashboard setup

What to set in the Stripe Dashboard for AE Stripe, and why. Keys and webhooks are separate in test and live
mode: set them up in test mode first, then again in live mode.

## Keys

A restricted key limits what someone can do if it leaks. Create a separate key for each mode.

1. Sign in to the Stripe account that receives payments. Select test or live mode.
2. Open [**Developers > API keys**](https://dashboard.stripe.com/apikeys). Choose **Create restricted key**, then **Custom permissions**.
3. Set the 10 [Stripe API permissions](settings.md#stripe-api-permissions). Leave all others at **None**.
4. Name the key after your shop and save it in a password manager immediately. Stripe may show it only once.
5. In Paymenter, paste the restricted key (`rk_test_…` or `rk_live_…`) and the publishable key (`pk_…`) from the same account
   and mode.

Before saving a new restricted key, Paymenter checks all 10 permissions without changing anything in Stripe. If any are missing,
Paymenter lists them and leaves any saved key in place. In Stripe, choose **Edit** on the new key, add the missing permissions
and save. Save again in Paymenter with the same key.

## Webhook

- [ ] Enable the gateway, then check that the **Webhooks** tab in Workbench (**Developers > Workbench > Webhooks**) lists
  `https://<your site>/extensions/ae-stripe/webhook`. Enabling creates it with API version `2026-12-16.endive` and the
  events below. The site must answer over HTTPS. Without these events, payments finished after a bank check, Auto Pay
  renewals, and refunds or disputes made in the Dashboard never reach Paymenter.

| Events | What AE Stripe does with them |
| --- | --- |
| `payment_intent.succeeded`, `payment_intent.processing`, `payment_intent.payment_failed` | Marks the invoice paid, pending or failed; saves the card if the customer chose to |
| `setup_intent.succeeded` | Saves a card added in **Account > Payment methods** |
| `setup_intent.setup_failed` | Counts a failed bank check when adding a card toward the card limits |
| `charge.succeeded`, `charge.updated` | Records Stripe's fee on the payment |
| `refund.created`, `refund.updated`, `refund.failed` | Records refunds, including ones made in the Dashboard |
| `charge.dispute.created`, `charge.dispute.updated`, `charge.dispute.closed`, `charge.dispute.funds_reinstated` | Records disputes and money the bank gives back; keeps the customer's hosting suspended while a dispute is open or a dispute bill is unpaid |
| `payment_method.automatically_updated` | Stores the new expiry and last four digits of a saved card after its bank reissues it |
| `radar.early_fraud_warning.created` | Tells staff about an [early fraud warning](#early-fraud-warnings) on a payment |

For payments with no receipt or linked gateway, staff get one notice each for an inquiry, an open dispute and a loss,
or just the loss notice if the first check shows a loss. The notice links to Stripe and names an imported invoice only
when one transaction matches the PaymentIntent or charge ID, full payment amount and currency. AE Stripe leaves invoices and
hosting unchanged, creates no bill and sends no refund notices for these payments.

If you edit the endpoint, keep these events. If an update of AE Stripe adds one, save the gateway once and it is added to
your endpoint. You can keep an existing endpoint while its API version has the same release
name (`endive`), which Stripe [keeps compatible](https://docs.stripe.com/webhooks/versioning). One on another release is
refused when you save credentials; the message says how to replace it.

## Payment methods

When Paymenter requires email verification, **Add card** needs a confirmed email unless the customer has a paid
invoice or an active service. **Add card** and **Pay** allow five failed cards per account and ten per network each hour.
After 30 failed attempts across customers who have never paid, those customers cannot add a card or pay with a new
one until one hour after the first failure. Gateway staff get one notice with the reopening time. Payments already
under way can finish, and customers can pay with saved cards because those cards already passed the bank check.

- [ ] In the **Payment methods** settings, keep **Cards** and **Link** on. AE Stripe offers only these two, because they
  are the ones a saved payment and Auto Pay can charge later. Other methods you turn on are not shown.

## Customer emails

In the **Customer emails** settings:

- [ ] Turn off **Successful payments**. Paymenter already emails the customer when an invoice is paid, so they would
  get two receipts. AE Stripe sets no `receipt_email`, which would make Stripe send a receipt anyway.
- [ ] Turn off **Refunds**. AE Stripe emails the customer once about each new refund of its payments that Stripe confirms,
  including one you make in the Dashboard.

## Statement descriptor

- [ ] In the **Public details** settings, set a statement descriptor and a shortened descriptor that customers
  recognize, plus a support phone and support site URL. Card statements show the descriptor, and Stripe's email
  receipts show the support details. A charge the customer does not recognize is a common cause of fraud disputes.
  Payments for invoices with a domain add the suffix `DOMAIN` to the shortened descriptor (the statement shows
  `PREFIX* DOMAIN`).

## 3D Secure

- [ ] Keep **Request 3D Secure for customer payments** on Domains or large payments in the gateway settings. A customer paying for
  a domain registration or transfer, or more than the amount set beside it (200 by default), is then asked for
  3D Secure; smaller renewals and Auto Pay charges are not. A registered domain
  cannot be taken back, and a fraud dispute on a payment that passed 3D Secure usually falls on the card issuer instead
  of you. Stripe does not promise this, and other dispute reasons, such as product not received, are not covered. In
  the US, asking for 3D Secure can lower approval rates, which is why it stays on domain purchases and larger payments.
- Optional: a Radar rule such as `Request 3D Secure if :risk_level: != 'normal'` covers other payments, but custom rules
  need Radar Plus or Pro, billed per screened payment (stripe.com/radar/pricing).

## Early fraud warnings

A card issuer can report a payment as likely fraud before the customer disputes it. AE Stripe then tells staff who can
edit invoices once, with a link to the invoice, and changes nothing else. Many of these warnings become disputes. A full
refund before then avoids the dispute and its fee, but a registered domain cannot be returned to the registrar, so its
cost is lost either way. The restricted key needs no extra permission. To test it, pay in test mode with the card
[`4000 0000 0000 5423`](https://docs.stripe.com/testing#disputes).

## Dispute prevention (optional)

Each resolution costs as much as a dispute fee or more ($15 Visa, $29 Mastercard on standard US pricing, against the $15
dispute fee) and always refunds the payment. Resolved disputes do not count toward your dispute rate, so this suits a
host that must lower that rate; otherwise contest disputes with evidence.

- [ ] Enroll in the **Dispute settings**, then add a resolution rule in **Radar > Rules** with a cap you choose:

  ```
  Resolve dispute if :amount_in_usd: <= 20.00 and not (:statement_descriptor: INCLUDES 'DOMAIN')
  ```

  Check the rule in test mode first: Stripe does not document whether `:statement_descriptor:` includes the `DOMAIN`
  suffix, so open a test dispute on a domain payment and backtest the rule. Domains are left out because the registrar
  is already paid; contest those with the registration record. Resolution covers only Visa and Mastercard, full-amount
  disputes on payments not yet refunded, and disputes opened after you enroll.

  AE Stripe records the refund, suspends the hosting the payment bought (domains are left alone), turns Auto Pay off
  and tells the customer once, by email and on their dashboard. The refund has its own email. The service keeps its paid-through date, so
  Paymenter terminates it by your termination setting unless staff unsuspend it.
