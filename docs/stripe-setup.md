# Stripe Dashboard setup

What to set in the Stripe Dashboard for AE Stripe, and why. Keys and webhooks are separate in test and live
mode: set them up in test mode first, then again in live mode.

## Keys

- [ ] Create a restricted API key with the permissions in [Stripe API permissions](settings.md#stripe-api-permissions),
  and paste it with the publishable key from the same account and mode. A restricted key limits what a leaked key can
  do. A missing permission makes the action that needs it fail, for example saving a card or sending a refund.

## Webhook

- [ ] Enable the gateway, then check that **Developers > Webhooks** lists
  `https://<your site>/extensions/ae-stripe/webhook`. Enabling creates it with API version `2026-11-18.endive` and the
  events below. The site must answer over HTTPS. Without these events, payments finished after a bank check, Auto Pay
  renewals, and refunds or disputes made in the Dashboard never reach Paymenter.

| Events | What AE Stripe does with them |
| --- | --- |
| `payment_intent.succeeded`, `payment_intent.processing`, `payment_intent.payment_failed` | Marks the invoice paid, pending or failed; saves the card if the customer chose to |
| `setup_intent.succeeded` | Saves a card added in **Account > Payment methods** |
| `charge.succeeded`, `charge.updated` | Records Stripe's fee on the payment |
| `refund.created`, `refund.updated`, `refund.failed` | Records refunds, including ones made in the Dashboard |
| `charge.dispute.created`, `charge.dispute.updated`, `charge.dispute.closed` | Records disputes and holds the service while one is open |
| `invoice.created`, `invoice.payment_succeeded`, `subscription_schedule.canceled` | Keeps subscriptions moved from Paymenter's bundled Stripe gateway in step |

If you edit the endpoint, keep these events. An existing endpoint on another API version is refused when you save;
the message says how to replace it.

## Payment methods

- [ ] In the **Payment methods** settings, keep **Cards** and **Link** on. AE Stripe offers only these two, because they
  are the ones a saved payment and Auto Pay can charge later. Other methods you turn on are not shown.

## Customer emails

In the **Customer emails** settings:

- [ ] Turn off **Successful payments**. Paymenter already emails the customer when an invoice is paid, so they would
  get two receipts.
- [ ] Leave **Refunds** on. AE Stripe emails the customer only about refunds it sends itself (an overpayment returned
  automatically). A refund you make in the Dashboard reaches the customer only through this email.

## Statement descriptor

- [ ] In the **Public details** settings, set a statement descriptor and a shortened descriptor that customers
  recognize, plus a support phone or URL. Every charge shows these. A charge the customer does not recognize is a
  common cause of fraud disputes. Payments for invoices with a domain add the suffix `DOMAIN` to the shortened
  descriptor, which the dispute rule below reads.

## Radar and disputes

- [ ] In **Radar > Rules**, add:

  ```
  Request 3D Secure if :risk_level: != 'normal' and not :is_off_session:
  ```

  A fraud dispute on a payment that passed 3D Secure usually becomes the card issuer's loss instead of yours (Stripe
  does not promise it for every payment). Only riskier payments get the extra step. Auto Pay renewals run without the
  customer present and cannot show it, so the rule skips them. Custom rules need a Radar plan that includes them.

- [ ] Enroll in dispute prevention in the **Disputes** settings, then add one resolution rule in **Radar > Rules**:

  ```
  Resolve dispute if :amount_in_usd: <= 20.00 and not (:statement_descriptor: INCLUDES 'DOMAIN')
  ```

  A resolved dispute is refunded before it becomes a chargeback, with no dispute fee, though Stripe charges a fee
  for each resolution. The amount cap keeps automatic refunds to small payments; contest larger
  ones with evidence. Domain registrations are left out because a registered domain cannot be taken back, so a refund
  loses its cost; contest those with the registration record.

  AE Stripe records the refund, turns Auto Pay off so the same card is not charged again, and emails the customer
  once. The service is not suspended and runs to its paid-through date.
