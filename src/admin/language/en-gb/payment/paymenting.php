<?php
// Heading
$_['heading_title']             = 'Paymenting - Crypto Payments';

// Text
$_['text_extension']            = 'Extensions';
$_['text_success']              = 'Success: Paymenting settings saved.';
$_['text_edit']                 = 'Edit Paymenting';
$_['text_general']              = 'General';
$_['text_connection']           = 'Connection';
$_['text_payment']              = 'Payment';
$_['text_order_statuses']       = 'Order statuses';
$_['text_other']                = 'Other';
$_['text_recheck']              = 'Background re-check';
$_['text_customer_chooses']     = 'Customer chooses';
$_['text_secret_saved']         = 'Saved: %s';
$_['text_no_keys']              = 'Enter the API key and the secret key. Until then the payment method is hidden at checkout.';
$_['text_connected']            = 'Connected to the gateway.';
$_['text_connected_site']       = 'Connected to the gateway (site: %s).';
$_['text_maintenance']          = 'The gateway is in maintenance:';
$_['text_not_connected']        = 'Could not connect to the gateway:';
$_['text_currency_unsupported'] = 'Your store currency (%s) is not accepted by the gateway, so this payment method is hidden at checkout for it. Accepted: %s.';
$_['text_no_https']             = 'Your store does not use HTTPS. The gateway may refuse its webhook URL; payments are still picked up by the background re-check.';
$_['text_cron_description']     = 'Paymenting: re-checks unpaid crypto orders with the gateway (expiry, confirmations, partial payments, lost webhooks).';
$_['text_cron_registered']      = 'The "paymenting" job is registered in OpenCart cron jobs (runs at most once an hour).';
$_['text_cron_missing']         = 'The "paymenting" cron job is not registered. Reinstall the extension, or use the URL below.';
$_['text_cron_page']            = 'Cron jobs';
$_['text_checked']              = 'The order was checked with the gateway.';
$_['text_no_invoice']           = 'No Paymenting invoice has been created for this order yet.';
$_['text_current']              = 'current';

// Gateway statuses
$_['text_status_pending']       = 'Waiting for currency choice';
$_['text_status_awaiting']      = 'Waiting for payment';
$_['text_status_confirming']    = 'Confirming on the blockchain';
$_['text_status_underpaid']     = 'Partly paid';
$_['text_status_completed']     = 'Paid';
$_['text_status_expired']       = 'Expired';
$_['text_status_failed']        = 'Failed';
$_['text_status_late']          = 'Late payment - decide in the panel';
$_['text_status_refunded']      = 'Refunded';

// Entry
$_['entry_status']              = 'Status';
$_['entry_title']               = 'Title';
$_['entry_webhook']             = 'Webhook URL';
$_['entry_paid_status']         = 'Paid';
$_['entry_hold_status']         = 'On hold';
$_['entry_cancel_status']       = 'Cancelled';
$_['entry_failed_status']       = 'Failed';
$_['entry_geo_zone']            = 'Geo Zone';
$_['entry_sort_order']          = 'Sort Order';
$_['entry_debug']               = 'Debug log';
$_['entry_cron_url']            = 'Direct cron URL';

// Help
$_['help_title']                = 'Shown to the customer at checkout. Leave empty for the standard text.';
$_['help_secret']               = 'Starts with sk_. Checks that notifications really come from the gateway. Never shown again after saving.';
$_['help_secret_saved']         = 'A secret key is saved. Leave empty to keep it, or type a new one to replace it.';
$_['help_gateway_url']          = 'Leave as is unless Paymenting support tells you otherwise.';
$_['help_expires']              = 'The invoice expires after this time and the order is cancelled. Money that arrives later waits in the panel to be accepted or refunded.';
$_['help_paid_status']          = 'Once the payment is confirmed on the blockchain.';
$_['help_hold_status']          = 'Payment seen but not final: waiting for confirmations, partly paid, late, or an amount that does not match.';
$_['help_cancel_status']        = 'The invoice expired without payment, or was refunded.';
$_['help_failed_status']        = 'The payment failed.';
$_['help_debug']                = 'Writes details to storage/logs/paymenting.log. Turn on only while troubleshooting (errors are always logged).';
$_['help_recheck']              = 'The gateway pushes a webhook when a payment completes, but expiry, confirmations and partial payments are only learned by asking it. Unpaid orders of the last 7 days are re-checked by the cron job; a customer coming back from the payment page is checked at once.';
$_['help_cron_url']             = 'OpenCart runs its cron jobs hourly. For faster updates, call this URL every 5 minutes from your server (e.g. wget -q -O /dev/null "URL"). Keep it private.';

// Column
$_['column_invoice']            = 'Invoice';
$_['column_status']             = 'Status';
$_['column_amount']             = 'Amount';
$_['column_received']           = 'Received';
$_['column_transaction']        = 'Transaction';
$_['column_checked']            = 'Last check';
$_['column_action']             = 'Action';

// Button
$_['button_check']              = 'Check now';
$_['button_panel']              = 'Open in panel';
$_['button_pay_page']           = 'Payment page';

// Error
$_['error_permission']          = 'Warning: You do not have permission to modify Paymenting!';
$_['error_warning']             = 'Warning: Please check the form carefully for errors!';
$_['error_api_key']             = 'The API key starts with pk_.';
$_['error_api_secret']          = 'The secret key starts with sk_.';
$_['error_gateway_url']         = 'Enter a full URL, e.g. https://account.paymenting.io';
$_['error_expires_in']          = 'Between 5 and 1440 minutes.';
$_['error_order']               = 'Order not found.';
$_['error_check']               = 'Paymenting check failed: %s';
