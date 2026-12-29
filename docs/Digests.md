# Safety audit email digests

Digests are off by default. They summarize comparisons between two completed coverage audits in the same store view. The message contains aggregate counts. Product identifiers, product details, review notes, incidents, order and customer information, and report links stay in Magento Admin.

## Enable delivery

1. Open **Stores → Configuration → KramKit → EU Product Safety** and select the storefront store view.
2. In **Safety Audit Email Digest**, set **Send Completed Comparison Digests** to **Yes** and enter one **Authorized Digest Recipient**. Override the inherited value for both fields and save.
3. Confirm Magento cron is running and the store's General Contact sender and email transport are configured.

Set both values directly on the intended store view. Default and website values do not grant digest authorization. For command-line configuration, use store-scoped database values for `kramkit_safety/digest/enabled` and `kramkit_safety/digest/recipient`.

The first audit creates a baseline. Completed comparisons from Admin, CLI, and scheduled audits can queue a digest. Turning on digests leaves the saved report history unchanged. Magento cron processes queued messages every five minutes. Disabling delivery or changing or clearing the recipient invalidates pending authorization. A handoff already in progress can finish.

## Check a comparison

Open **Catalog → Safety Audits** and select the store view and completed run. The digest record follows the run's retention. Pending digests and in-progress handoffs can keep older comparisons available for up to one day after completion.

| Status | Meaning |
| --- | --- |
| No digest | This run did not queue a digest. Check for an authorized recipient and a previous completed audit in this store view. |
| Pending | The next cron pass can prepare the email. After a preparation failure, the retry is scheduled for 15 minutes later. |
| Dispatching | Magento has reserved the single mail handoff for this comparison. |
| Sent | The configured Magento email transport accepted the handoff. Check the recipient mailbox or mail service for final delivery. |
| Failed | All three preparation attempts were exhausted. Check sender configuration, email availability, and the template. |
| Cancelled | The store is inactive, delivery is disabled, or the recipient authorization changed after the comparison. |
| Uncertain | The transport reported a handoff error, or the worker stopped before recording the result. Check the mail service before arranging a manual follow-up. |

Magento attempts a handoff at most once per comparison. A dispatch without a recorded outcome is marked uncertain after 30 minutes. The next successful comparison can generate a new digest.
