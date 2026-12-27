<?php
/**
 * Paymenting — order logic shared by checkout, the webhook, the return page, the background
 * re-check (cron) and the admin "Check now" button, so every path makes the same decision.
 * The decision itself comes from the shared core (Paymenting\Core\Decision).
 *
 * @package Paymenting
 */
namespace Opencart\Catalog\Model\Extension\Paymenting\Payment;

use Paymenting\Core\ApiException;
use Paymenting\Core\Client;
use Paymenting\Core\Decision;
use Paymenting\Core\I18n;
use Paymenting\Core\Webhook;

require_once dirname(__DIR__, 3) . '/system/library/paymenting_core/autoload.php';

class Paymenting extends \Opencart\System\Engine\Model {
	const VERSION = '1.0.0';

	/** Orders checked per cron run (the gateway allows 300 reads a minute). */
	const BATCH = 40;

	/** How long after creation an unpaid order is still checked. */
	const MAX_AGE_DAYS = 7;

	/** Used only while the gateway's currency list cannot be read. */
	const FALLBACK_CURRENCIES = ['USD' => 2, 'EUR' => 2, 'GBP' => 2, 'IRR' => 0, 'IRT' => 0, 'AED' => 2, 'TRY' => 2, 'CAD' => 2, 'AUD' => 2, 'JPY' => 0, 'CNY' => 2, 'CHF' => 2, 'USDT' => 2];

	const PAGE_LANGUAGES = ['fa', 'en', 'ar', 'tr'];

	// ── Checkout ─────────────────────────────────────────────────

	/**
	 * Payment method at checkout: only when enabled, both keys are set, the currency is
	 * accepted by the gateway and the cart has no subscription.
	 *
	 * @param array $address
	 *
	 * @return array
	 */
	public function getMethods(array $address = []): array {
		if (!$this->isReady() || $this->cart->hasSubscription()) {
			return [];
		}

		$currency = isset($this->session->data['currency']) ? (string)$this->session->data['currency'] : (string)$this->config->get('config_currency');

		if (!$this->currencySupported($currency)) {
			return [];
		}

		$geo_zone_id = (int)$this->config->get('payment_paymenting_geo_zone_id');

		if ($geo_zone_id && $this->config->get('config_checkout_payment_address')) {
			$query = $this->db->query("SELECT `zone_to_geo_zone_id` FROM `" . DB_PREFIX . "zone_to_geo_zone` WHERE `geo_zone_id` = '" . $geo_zone_id . "' AND `country_id` = '" . (int)($address['country_id'] ?? 0) . "' AND (`zone_id` = '" . (int)($address['zone_id'] ?? 0) . "' OR `zone_id` = '0') LIMIT 1");

			if (!$query->num_rows) {
				return [];
			}
		}

		$title = $this->title();

		return [
			'code'       => 'paymenting',
			'name'       => $title,
			'option'     => [
				'paymenting' => [
					'code' => 'paymenting.paymenting',
					'name' => $title
				]
			],
			'sort_order' => $this->config->get('payment_paymenting_sort_order')
		];
	}

	/**
	 * Creates (or re-uses) the gateway invoice for an order.
	 *
	 * @param int $order_id
	 *
	 * @return array ['redirect' => url] | ['paid' => true] | ['error' => customer message]
	 */
	public function createInvoice(int $order_id): array {
		$locale = (string)$this->config->get('config_language');

		$this->load->language('extension/paymenting/payment/paymenting');
		$this->load->model('checkout/order');

		$order = $this->model_checkout_order->getOrder($order_id);

		if (!$order) {
			return ['error' => $this->language->get('error_order')];
		}

		if ($this->isPaid($order)) {
			return ['paid' => true];
		}

		$code = strtoupper((string)$order['currency_code']);
		$list = $this->gatewayCurrencies();

		if (!isset($list[$code])) {
			return ['error' => I18n::t('err_currency', [], $locale)];
		}

		$amount = round((float)$this->currency->format((float)$order['total'], (string)$order['currency_code'], (float)$order['currency_value'], false), (int)$list[$code]);

		$payload = [
			'amount'         => $amount,
			'currency'       => $code,
			'crypto'         => trim((string)$this->config->get('payment_paymenting_crypto')),
			'order_id'       => (string)$order_id,
			'customer_email' => filter_var((string)$order['email'], FILTER_VALIDATE_EMAIL) ? (string)$order['email'] : '',
			'customer_name'  => trim($order['firstname'] . ' ' . $order['lastname']),
			'description'    => sprintf($this->language->get('text_description'), $order_id, html_entity_decode((string)$order['store_name'], ENT_QUOTES, 'UTF-8')),
			'callback_url'   => $this->webhookUrl(),
			'redirect_url'   => $this->url->link('extension/paymenting/payment/paymenting.back', 'language=' . $locale . '&order_id=' . $order_id . '&token=' . $this->returnToken($order_id), true),
			'expires_in'     => $this->expiresIn(),
			'lang'           => $this->pageLanguage()
		];

		try {
			$payment = $this->client()->createPayment($payload);
		} catch (ApiException $e) {
			$this->log('Invoice for order ' . $order_id . ' failed: ' . $e->getErrorCode() . ' ' . $e->getMessage(), true);

			if ((int)$order['order_status_id']) {
				$this->history($order_id, (int)$order['order_status_id'], I18n::t('invoice_failed', [$e->getMessage()], $this->notesLocale()));
			}

			return ['error' => I18n::apiError($e, $locale)];
		}

		if (empty($payment['uuid']) || empty($payment['payment_url'])) {
			$this->log('The gateway response had no payment URL (order ' . $order_id . ').', true);

			return ['error' => I18n::t('err_unreachable', [], $locale)];
		}

		$this->savePayment($order, $payment, $amount, $code);

		$this->log('Order ' . $order_id . ' sent to invoice ' . $payment['uuid'] . '.');

		return ['redirect' => (string)$payment['payment_url']];
	}

	/**
	 * Stores the invoice; every uuid ever created stays, the latest row is the current one.
	 */
	private function savePayment(array $order, array $payment, float $amount, string $currency): void {
		$order_id = (int)$order['order_id'];
		$uuid     = substr(preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$payment['uuid']), 0, 64);
		$pay_url  = substr((string)$payment['payment_url'], 0, 512);
		$status   = isset($payment['status']) ? substr(preg_replace('/[^a-z_]/', '', strtolower((string)$payment['status'])), 0, 32) : 'awaiting';
		$expires  = !empty($payment['expires_at']) ? strtotime((string)$payment['expires_at']) : false;
		$expires  = $expires ?: time() + $this->expiresIn() * 60;
		$current  = $this->getCurrent($order_id);
		$is_new   = !$current || $current['uuid'] !== $uuid;

		$existing = $this->db->query("SELECT * FROM `" . DB_PREFIX . "paymenting_payment` WHERE `uuid` = '" . $this->db->escape($uuid) . "' LIMIT 1")->row;

		if ($existing && !$is_new) {
			$this->db->query("UPDATE `" . DB_PREFIX . "paymenting_payment` SET `pay_url` = '" . $this->db->escape($pay_url) . "', `expires_at` = '" . (int)$expires . "', `amount` = '" . (float)$amount . "', `currency` = '" . $this->db->escape($currency) . "' WHERE `paymenting_payment_id` = '" . (int)$existing['paymenting_payment_id'] . "'");
		} else {
			// The gateway may hand back an older open invoice: it becomes the latest (current) row again.
			if ($existing) {
				$this->db->query("DELETE FROM `" . DB_PREFIX . "paymenting_payment` WHERE `paymenting_payment_id` = '" . (int)$existing['paymenting_payment_id'] . "'");
			}

			$this->db->query("INSERT INTO `" . DB_PREFIX . "paymenting_payment` SET `order_id` = '" . $order_id . "', `uuid` = '" . $this->db->escape($uuid) . "', `amount` = '" . (float)$amount . "', `currency` = '" . $this->db->escape($currency) . "', `status` = '" . $this->db->escape($status) . "', `state` = '', `pay_url` = '" . $this->db->escape($pay_url) . "', `tx_hash` = '', `crypto` = '', `received` = '', `expires_at` = '" . (int)$expires . "', `checked_at` = '0', `created_at` = NOW()");
		}

		$note      = $is_new ? I18n::t('invoice_created', [$uuid, $amount . ' ' . $currency], $this->notesLocale()) : '';
		$status_id = (int)$order['order_status_id'];

		// The order stays "pending" until money is seen on the blockchain, so the customer can still pay.
		if (!$status_id || in_array($status_id, [$this->statusId('cancelled'), $this->statusId('failed')], true)) {
			$this->history($order_id, $this->statusId('pending'), $note);
		} elseif ($note !== '') {
			$this->history($order_id, $status_id, $note);
		}
	}

	// ── Webhook / re-check ───────────────────────────────────────

	/**
	 * Order a gateway payment belongs to: by uuid (or the parent of a repeat deposit), else by
	 * order_id when that order was placed with this payment method.
	 *
	 * @param array $data
	 *
	 * @return int 0 when not found
	 */
	public function findOrderId(array $data): int {
		foreach (['payment_id', 'parent_payment_id'] as $key) {
			if (empty($data[$key]) || !is_string($data[$key])) {
				continue;
			}

			$query = $this->db->query("SELECT `order_id` FROM `" . DB_PREFIX . "paymenting_payment` WHERE `uuid` = '" . $this->db->escape(substr($data[$key], 0, 64)) . "' LIMIT 1");

			if ($query->num_rows) {
				return (int)$query->row['order_id'];
			}
		}

		if (!empty($data['order_id']) && ctype_digit((string)$data['order_id'])) {
			$this->load->model('checkout/order');

			$order = $this->model_checkout_order->getOrder((int)$data['order_id']);

			if ($order && $this->isOurs($order)) {
				return (int)$order['order_id'];
			}
		}

		return 0;
	}

	/**
	 * Applies a payment state (webhook body, or Webhook::fromApi(getPayment())) to the order.
	 *
	 * @param int   $order_id
	 * @param array $data
	 *
	 * @return void
	 */
	public function apply(int $order_id, array $data): void {
		$lock = $this->lock('o' . $order_id, 10);

		try {
			$this->load->model('checkout/order');

			$order = $this->model_checkout_order->getOrder($order_id);

			if (!$order) {
				return;
			}

			$current   = $this->getCurrent($order_id);
			$status_id = (int)$order['order_status_id'];
			$paid      = $this->isPaid($order);

			$context = [
				'paid'              => $paid,
				'status'            => $this->statusKey($status_id),
				'current_uuid'      => $current ? (string)$current['uuid'] : '',
				'state'             => $current ? (string)$current['state'] : '',
				'expected_amount'   => $current ? (float)$current['amount'] : null,
				'expected_currency' => $current ? (string)$current['currency'] : null
			];

			$decision = Decision::decide($context, $data, $this->notesLocale());

			if ($decision['state'] === null) {
				return; // the same state reported twice changes nothing
			}

			$notes = implode("\n", $decision['notes']);

			switch ($decision['action']) {
				case 'paid':
					if ($paid) {
						$this->noteOnly($order_id, $status_id, $notes);
					} else {
						$this->history($order_id, $this->statusId('paid'), $notes, true);
						$this->log('Order ' . $order_id . ' marked as paid (' . ($data['payment_id'] ?? '') . ').');
					}
					break;

				case 'hold':
					if (in_array($context['status'], ['pending', 'failed', 'cancelled'], true)) {
						$this->history($order_id, $this->statusId('on_hold'), $notes);
					} else {
						$this->noteOnly($order_id, $status_id, $notes);
					}
					break;

				case 'cancel':
					$this->history($order_id, $this->statusId('cancelled'), $notes);
					break;

				case 'fail':
					$this->history($order_id, $this->statusId('failed'), $notes);
					break;

				default:
					$this->noteOnly($order_id, $status_id, $notes);
			}

			if ($current) {
				$this->db->query("UPDATE `" . DB_PREFIX . "paymenting_payment` SET `state` = '" . $this->db->escape(substr((string)$decision['state'], 0, 255)) . "' WHERE `paymenting_payment_id` = '" . (int)$current['paymenting_payment_id'] . "'");
			}

			// Status and details of the invoice itself (repeat deposits have no row of their own).
			$uuid = isset($data['payment_id']) && is_string($data['payment_id']) ? substr($data['payment_id'], 0, 64) : '';

			if ($uuid !== '' && empty($data['parent_payment_id']) && $decision['status'] !== '') {
				$sql = "`status` = '" . $this->db->escape(substr(preg_replace('/[^a-z_]/', '', (string)$decision['status']), 0, 32)) . "'";

				if ($decision['tx'] !== '') {
					$sql .= ", `tx_hash` = '" . $this->db->escape(substr($decision['tx'], 0, 255)) . "'";
				}

				if (!empty($decision['details']['crypto'])) {
					$sql .= ", `crypto` = '" . $this->db->escape(substr((string)$decision['details']['crypto'], 0, 64)) . "'";
				}

				if (!empty($decision['details']['received'])) {
					$sql .= ", `received` = '" . $this->db->escape(substr((string)$decision['details']['received'], 0, 64)) . "'";
				}

				$this->db->query("UPDATE `" . DB_PREFIX . "paymenting_payment` SET " . $sql . " WHERE `uuid` = '" . $this->db->escape($uuid) . "' AND `order_id` = '" . $order_id . "'");
			}
		} finally {
			$this->unlock($lock);
		}
	}

	/**
	 * Asks the gateway about the order's current invoice and applies the answer.
	 *
	 * @param int $order_id
	 * @param int $min_interval Seconds since the last check below which nothing is asked (0 = always)
	 *
	 * @return array ok, skipped, error, temporary
	 */
	public function refresh(int $order_id, int $min_interval = 0): array {
		$current = $this->getCurrent($order_id);

		if (!$current) {
			return ['ok' => false, 'skipped' => false, 'error' => 'NO_INVOICE', 'temporary' => false];
		}

		if ($min_interval > 0 && time() - (int)$current['checked_at'] < $min_interval) {
			return ['ok' => true, 'skipped' => true, 'error' => '', 'temporary' => false];
		}

		$this->db->query("UPDATE `" . DB_PREFIX . "paymenting_payment` SET `checked_at` = '" . time() . "' WHERE `paymenting_payment_id` = '" . (int)$current['paymenting_payment_id'] . "'");

		try {
			$payment = $this->client()->getPayment((string)$current['uuid']);
		} catch (ApiException $e) {
			$this->log('Re-check of order ' . $order_id . ' failed: ' . $e->getErrorCode() . ' ' . $e->getMessage(), true);

			return ['ok' => false, 'skipped' => false, 'error' => $e->getMessage(), 'temporary' => $e->isTemporary()];
		}

		$this->apply($order_id, Webhook::fromApi($payment));

		return ['ok' => true, 'skipped' => false, 'error' => '', 'temporary' => false];
	}

	/**
	 * Background re-check of open orders (pending / on hold, last 7 days). The gateway sends no
	 * webhook for expiry, confirmations or partial payments, and a webhook can be lost.
	 *
	 * @return int orders checked
	 */
	public function runCron(): int {
		if (!$this->hasKeys()) {
			return 0;
		}

		$lock = $this->lock('cron', 0);

		if ($lock === '') {
			return 0; // another run is busy
		}

		$checked = 0;

		try {
			$statuses = array_unique([$this->statusId('pending'), $this->statusId('on_hold')]);

			$rows = $this->db->query("SELECT `p`.*, UNIX_TIMESTAMP(`o`.`date_added`) AS `created_ts` FROM `" . DB_PREFIX . "order` `o` INNER JOIN `" . DB_PREFIX . "paymenting_payment` `p` ON `p`.`paymenting_payment_id` = (SELECT MAX(`p2`.`paymenting_payment_id`) FROM `" . DB_PREFIX . "paymenting_payment` `p2` WHERE `p2`.`order_id` = `o`.`order_id`) WHERE `o`.`order_status_id` IN (" . implode(',', array_map('intval', $statuses)) . ") AND `o`.`date_added` > DATE_SUB(NOW(), INTERVAL " . (int)self::MAX_AGE_DAYS . " DAY) ORDER BY `o`.`date_added` DESC LIMIT " . (int)(self::BATCH * 3))->rows;

			foreach ($rows as $row) {
				if ($checked >= self::BATCH) {
					break;
				}

				if (!$this->isDue($row)) {
					continue;
				}

				$result = $this->refresh((int)$row['order_id']);
				$checked++;

				// The gateway is down or refusing us: try again next run.
				if (!$result['ok'] && $result['temporary']) {
					break;
				}
			}
		} finally {
			$this->unlock($lock);
		}

		if ($checked) {
			$this->log('Re-checked ' . $checked . ' order(s).');
		}

		return $checked;
	}

	/** Fresh orders every run, older ones less often (same schedule as the WooCommerce plugin). */
	private function isDue(array $row): bool {
		$now     = time();
		$age     = $now - (int)$row['created_ts'];
		$expires = (int)$row['expires_at'];

		if ($age < 7200 || ($expires && abs($now - $expires) < 3600)) {
			$every = 240;
		} elseif ($age < 86400) {
			$every = 900;
		} else {
			$every = 3600;
		}

		return $now - (int)$row['checked_at'] >= $every;
	}

	// ── Lookups ──────────────────────────────────────────────────

	/**
	 * Current (latest) invoice row of an order.
	 *
	 * @param int $order_id
	 *
	 * @return array
	 */
	public function getCurrent(int $order_id): array {
		return $this->db->query("SELECT * FROM `" . DB_PREFIX . "paymenting_payment` WHERE `order_id` = '" . (int)$order_id . "' ORDER BY `paymenting_payment_id` DESC LIMIT 1")->row;
	}

	/**
	 * The store treats the order as paid: our paid status, a complete status, or a processing
	 * status other than the ones this extension uses for unpaid orders.
	 *
	 * @param array $order
	 *
	 * @return bool
	 */
	public function isPaid(array $order): bool {
		$id = (int)$order['order_status_id'];

		if (!$id) {
			return false;
		}

		if ($id === $this->statusId('paid') || in_array($id, array_map('intval', (array)$this->config->get('config_complete_status')), true)) {
			return true;
		}

		$unpaid = [$this->statusId('pending'), $this->statusId('on_hold'), $this->statusId('cancelled'), $this->statusId('failed')];

		return in_array($id, array_map('intval', (array)$this->config->get('config_processing_status')), true) && !in_array($id, $unpaid, true);
	}

	/**
	 * Return-page token for an order (the return URL is not tied to the session, which a
	 * SameSite=Strict cookie loses on the way back from the payment page).
	 *
	 * @param int $order_id
	 *
	 * @return string
	 */
	public function returnToken(int $order_id): string {
		return substr(hash_hmac('sha256', 'return|' . $order_id, $this->secret()), 0, 24);
	}

	/**
	 * Key of the direct cron URL (same formula in the admin controller).
	 *
	 * @return string
	 */
	public function cronKey(): string {
		return substr(hash_hmac('sha256', 'cron', $this->secret()), 0, 24);
	}

	/**
	 * @return bool
	 */
	public function hasKeys(): bool {
		return trim((string)$this->config->get('payment_paymenting_api_key')) !== '' && $this->secret() !== '';
	}

	/**
	 * Accepted gateway currencies (code => decimals), cached for six hours.
	 *
	 * @return array
	 */
	public function gatewayCurrencies(): array {
		// The value carries its own time: the 4.0.2.x file cache does not expire entries on read.
		$cached = $this->cache->get('paymenting_fiat');

		if (is_array($cached) && isset($cached['t'], $cached['ttl'], $cached['list']) && is_array($cached['list']) && $cached['list'] && time() - (int)$cached['t'] < (int)$cached['ttl']) {
			return $cached['list'];
		}

		$list = [];

		try {
			$result = (new Client($this->gatewayUrl(), '', $this->userAgent(), 10))->fiatCurrencies();
			$rows   = isset($result['currencies']) && is_array($result['currencies']) ? $result['currencies'] : $result;

			foreach ($rows as $row) {
				if (is_array($row) && !empty($row['code'])) {
					$list[strtoupper((string)$row['code'])] = isset($row['decimals']) ? max(0, min(3, (int)$row['decimals'])) : 2;
				}
			}
		} catch (ApiException $e) {
			$this->log('Currency list could not be read: ' . $e->getMessage(), true);
		}

		$ttl = 21600;

		if (!$list) {
			$list = self::FALLBACK_CURRENCIES; // try the gateway again in an hour
			$ttl  = 3600;
		}

		$this->cache->set('paymenting_fiat', ['t' => time(), 'ttl' => $ttl, 'list' => $list], $ttl);

		return $list;
	}

	/**
	 * @param string $code
	 *
	 * @return bool
	 */
	public function currencySupported(string $code): bool {
		return isset($this->gatewayCurrencies()[strtoupper($code)]);
	}

	/**
	 * Debug log (storage/logs/paymenting.log). Never given keys.
	 *
	 * @param string $message
	 * @param bool   $always  Errors are written even with the debug log off
	 *
	 * @return void
	 */
	public function log(string $message, bool $always = false): void {
		if ($always || $this->config->get('payment_paymenting_debug')) {
			(new \Opencart\System\Library\Log('paymenting.log'))->write('Paymenting: ' . $message);
		}
	}

	// ── Helpers ──────────────────────────────────────────────────

	private function isReady(): bool {
		return (bool)$this->config->get('payment_paymenting_status') && $this->hasKeys();
	}

	private function isOurs(array $order): bool {
		$method = $order['payment_method'] ?? '';
		$code   = is_array($method) ? (string)($method['code'] ?? '') : (string)($order['payment_code'] ?? '');

		return strpos($code, 'paymenting.') === 0 || $code === 'paymenting';
	}

	private function title(): string {
		$titles = (array)$this->config->get('payment_paymenting_title');
		$title  = trim((string)($titles[$this->config->get('config_language_id')] ?? ''));

		$title  = $title !== '' ? $title : I18n::t('pay_title', [], (string)$this->config->get('config_language'));

		// OpenCart prints method names unescaped (and stores request data HTML-escaped): keep it that way.
		return htmlspecialchars($title, ENT_COMPAT, 'UTF-8');
	}

	private function secret(): string {
		return trim((string)$this->config->get('payment_paymenting_api_secret'));
	}

	private function gatewayUrl(): string {
		$url = trim((string)$this->config->get('payment_paymenting_gateway_url'));

		return $url !== '' ? rtrim($url, '/') : Client::DEFAULT_URL;
	}

	private function userAgent(): string {
		return 'Paymenting-OpenCart/' . self::VERSION . (defined('VERSION') ? ' (OpenCart ' . VERSION . ')' : '') . '; ' . (defined('HTTP_SERVER') ? HTTP_SERVER : '');
	}

	private function client(): Client {
		return new Client($this->gatewayUrl(), trim((string)$this->config->get('payment_paymenting_api_key')), $this->userAgent());
	}

	private function expiresIn(): int {
		$minutes = (int)$this->config->get('payment_paymenting_expires_in');

		return $minutes ? max(5, min(1440, $minutes)) : 30;
	}

	private function pageLanguage(): ?string {
		$setting = (string)$this->config->get('payment_paymenting_page_language');

		if (in_array($setting, self::PAGE_LANGUAGES, true)) {
			return $setting;
		}

		return I18n::pageLanguage((string)$this->config->get('config_language'));
	}

	private function webhookUrl(): string {
		return $this->url->link('extension/paymenting/payment/paymenting.webhook', '', true);
	}

	/** Order notes are read by the shop owner: admin language. */
	private function notesLocale(): string {
		$code = (string)$this->config->get('config_language_admin');

		return $code !== '' ? $code : (string)$this->config->get('config_language');
	}

	/**
	 * order_status_id for a role: pending (store default), paid, on_hold, cancelled, failed.
	 */
	private function statusId(string $role): int {
		$pending = (int)$this->config->get('config_order_status_id');

		switch ($role) {
			case 'paid':
				return (int)$this->config->get('payment_paymenting_paid_status_id') ?: 2;
			case 'on_hold':
				return (int)$this->config->get('payment_paymenting_hold_status_id') ?: $pending;
			case 'cancelled':
				return (int)$this->config->get('payment_paymenting_cancel_status_id') ?: 7;
			case 'failed':
				return (int)$this->config->get('payment_paymenting_failed_status_id') ?: 10;
			default:
				return $pending;
		}
	}

	/** order_status_id → Decision status key. */
	private function statusKey(int $id): string {
		if (!$id || $id === $this->statusId('pending')) {
			return 'pending';
		}

		foreach (['on_hold', 'cancelled', 'failed'] as $role) {
			if ($id === $this->statusId($role)) {
				return $role;
			}
		}

		return 'other';
	}

	private function history(int $order_id, int $status_id, string $comment, bool $notify = false): void {
		$this->load->model('checkout/order');

		$this->model_checkout_order->addHistory($order_id, $status_id, $comment, $notify);
	}

	/** Notes without a status change (none for an order that was never confirmed). */
	private function noteOnly(int $order_id, int $status_id, string $notes): void {
		if ($notes === '') {
			return;
		}

		if (!$status_id) {
			$this->log('Order ' . $order_id . ' (not confirmed): ' . $notes);

			return;
		}

		$this->history($order_id, $status_id, $notes);
	}

	/**
	 * MySQL named lock (server-wide, so the name includes this shop's database and prefix).
	 *
	 * @return string lock name, '' when not acquired
	 */
	private function lock(string $name, int $timeout): string {
		$lock = 'pm_' . substr(md5(DB_DATABASE . '|' . DB_PREFIX), 0, 12) . '_' . $name;

		try {
			$query = $this->db->query("SELECT GET_LOCK('" . $this->db->escape($lock) . "', " . (int)$timeout . ") AS `l`");

			return !empty($query->row['l']) ? $lock : '';
		} catch (\Throwable $e) {
			// GET_LOCK unavailable: the cron carries on (a name is returned), an order update carries on unlocked.
			return $timeout > 0 ? '' : $lock;
		}
	}

	private function unlock(string $lock): void {
		if ($lock === '') {
			return;
		}

		try {
			$this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($lock) . "')");
		} catch (\Throwable $e) {
			// released when the connection closes
		}
	}
}
