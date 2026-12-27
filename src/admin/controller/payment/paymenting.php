<?php
/**
 * Paymenting — settings page, install / uninstall, order tab and "Check now".
 *
 * @package Paymenting
 */
namespace Opencart\Admin\Controller\Extension\Paymenting\Payment;

use Paymenting\Core\ApiException;
use Paymenting\Core\Client;
use Paymenting\Core\I18n;

require_once dirname(__DIR__, 3) . '/system/library/paymenting_core/autoload.php';

class Paymenting extends \Opencart\System\Engine\Controller {
	const ROUTE = 'extension/paymenting/payment/paymenting';
	const CRON_CODE = 'paymenting';
	const PAGE_LANGUAGES = ['auto', 'fa', 'en', 'ar', 'tr'];

	/**
	 * Settings page.
	 *
	 * @return void
	 */
	public function index(): void {
		$this->load->language(self::ROUTE);

		$this->document->setTitle($this->language->get('heading_title'));

		$token  = 'user_token=' . $this->session->data['user_token'];
		$locale = (string)$this->config->get('config_language');

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token, true)],
			['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=payment', true)],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link(self::ROUTE, $token, true)]
		];

		$data['save'] = $this->url->link(self::ROUTE . '.save', $token, true);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=payment', true);

		// Labels shared with the other Paymenting integrations.
		foreach (['api_key', 'api_secret', 'gateway_url', 'crypto', 'expires', 'lang', 'lang_auto', 'keys_help', 'webhook_help'] as $key) {
			$data['entry_' . $key] = I18n::t('set_' . $key, [], $locale);
		}

		$secret = trim((string)$this->config->get('payment_paymenting_api_secret'));
		$key    = trim((string)$this->config->get('payment_paymenting_api_key'));
		$url    = $this->gatewayUrl();

		$data['payment_paymenting_status'] = (int)$this->config->get('payment_paymenting_status');
		$data['payment_paymenting_api_key'] = $key;
		$data['secret_saved'] = $secret !== '' ? sprintf($this->language->get('text_secret_saved'), substr($secret, 0, 3) . '…' . substr($secret, -4)) : '';
		$data['payment_paymenting_gateway_url'] = $url;
		$data['payment_paymenting_crypto'] = (string)$this->config->get('payment_paymenting_crypto');
		$data['payment_paymenting_expires_in'] = (int)$this->config->get('payment_paymenting_expires_in') ?: 30;
		$data['payment_paymenting_page_language'] = (string)$this->config->get('payment_paymenting_page_language') ?: 'auto';
		$data['payment_paymenting_geo_zone_id'] = (int)$this->config->get('payment_paymenting_geo_zone_id');
		$data['payment_paymenting_sort_order'] = (string)$this->config->get('payment_paymenting_sort_order');
		$data['payment_paymenting_debug'] = (int)$this->config->get('payment_paymenting_debug');

		$this->load->model('localisation/order_status');

		$data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

		$defaults = $this->defaultStatuses($data['order_statuses']);

		foreach (['paid', 'hold', 'cancel', 'failed'] as $role) {
			$data['payment_paymenting_' . $role . '_status_id'] = (int)$this->config->get('payment_paymenting_' . $role . '_status_id') ?: $defaults[$role];
		}

		$this->load->model('localisation/geo_zone');

		$data['geo_zones'] = $this->model_localisation_geo_zone->getGeoZones();

		// Title per store language (empty = the standard text in that language).
		$this->load->model('localisation/language');

		$titles = (array)$this->config->get('payment_paymenting_title');

		$data['languages'] = [];

		foreach ($this->model_localisation_language->getLanguages() as $language) {
			$data['languages'][] = [
				'language_id' => (int)$language['language_id'],
				'name'        => $language['name'],
				'value'       => (string)($titles[$language['language_id']] ?? ''),
				'placeholder' => I18n::t('pay_title', [], (string)$language['code'])
			];
		}

		$data['page_languages'] = [
			'auto' => I18n::t('set_lang_auto', [], $locale),
			'fa'   => 'فارسی',
			'en'   => 'English',
			'ar'   => 'العربية',
			'tr'   => 'Türkçe'
		];

		// Status of the connection and of the store currency.
		$data['notices'] = [];

		if ($key === '' || $secret === '') {
			$data['notices'][] = ['type' => 'warning', 'text' => $this->language->get('text_no_keys')];
		} else {
			try {
				$ping = (new Client($url, $key, $this->userAgent(), 10))->ping();
				$site = isset($ping['website']) && is_string($ping['website']) ? $ping['website'] : '';

				$data['notices'][] = ['type' => 'success', 'text' => $site !== '' ? sprintf($this->language->get('text_connected_site'), $site) : $this->language->get('text_connected')];
			} catch (ApiException $e) {
				$maintenance = $e->getErrorCode() === 'MAINTENANCE';

				$data['notices'][] = ['type' => $maintenance ? 'warning' : 'danger', 'text' => $this->language->get($maintenance ? 'text_maintenance' : 'text_not_connected') . ' ' . $e->getMessage()];
			}
		}

		try {
			$fiat  = (new Client($url, '', $this->userAgent(), 10))->fiatCurrencies();
			$rows  = isset($fiat['currencies']) && is_array($fiat['currencies']) ? $fiat['currencies'] : $fiat;
			$codes = [];

			foreach ($rows as $row) {
				if (is_array($row) && !empty($row['code'])) {
					$codes[] = strtoupper((string)$row['code']);
				}
			}

			$store_currency = strtoupper((string)$this->config->get('config_currency'));

			if ($codes && !in_array($store_currency, $codes, true)) {
				$data['notices'][] = ['type' => 'danger', 'text' => sprintf($this->language->get('text_currency_unsupported'), $store_currency, implode(', ', $codes))];
			}
		} catch (ApiException $e) {
			// The connection notice above already tells what is wrong.
		}

		if (defined('HTTP_CATALOG') && stripos(HTTP_CATALOG, 'https://') !== 0) {
			$data['notices'][] = ['type' => 'warning', 'text' => $this->language->get('text_no_https')];
		}

		// Cryptocurrencies enabled on the gateway.
		$data['cryptos'] = [];

		try {
			$result = (new Client($url, '', $this->userAgent(), 10))->currencies();
			$items  = isset($result['currencies']) && is_array($result['currencies']) ? $result['currencies'] : $result;

			foreach ($items as $item) {
				if (is_array($item) && !empty($item['symbol'])) {
					$data['cryptos'][(string)$item['symbol']] = (isset($item['name']) ? $item['name'] : $item['symbol']) . ' (' . $item['symbol'] . ')';
				}
			}
		} catch (ApiException $e) {
			// Free text then.
		}

		if ($data['payment_paymenting_crypto'] !== '' && !isset($data['cryptos'][$data['payment_paymenting_crypto']])) {
			$data['cryptos'][$data['payment_paymenting_crypto']] = $data['payment_paymenting_crypto'];
		}

		$catalog = defined('HTTP_CATALOG') ? HTTP_CATALOG : '';

		$data['webhook_url'] = $catalog . 'index.php?route=' . self::ROUTE . '.webhook';
		$data['cron_url'] = $secret !== '' ? $catalog . 'index.php?route=' . self::ROUTE . '.cron&key=' . substr(hash_hmac('sha256', 'cron', $secret), 0, 24) : '';
		$data['cron_registered'] = (bool)$this->getCron();
		$data['cron_page'] = $this->url->link('marketplace/cron', $token, true);

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}

	/**
	 * Saves the settings (AJAX form).
	 *
	 * @return void
	 */
	public function save(): void {
		$this->load->language(self::ROUTE);

		$json = [];

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		$post = $this->request->post;

		// OpenCart HTML-escapes the request; keys and URLs are stored as typed.
		$text = function (string $name) use ($post): string {
			return isset($post[$name]) && is_scalar($post[$name]) ? trim(html_entity_decode((string)$post[$name], ENT_QUOTES, 'UTF-8')) : '';
		};

		$api_key = $text('payment_paymenting_api_key');
		$secret  = $text('payment_paymenting_api_secret');
		$url     = rtrim($text('payment_paymenting_gateway_url'), '/');
		$expires = (int)$text('payment_paymenting_expires_in');
		$lang    = $text('payment_paymenting_page_language');
		$crypto  = substr(preg_replace('/[^A-Za-z0-9_\-]/', '', $text('payment_paymenting_crypto')), 0, 32);

		if ($secret === '') {
			$secret = trim((string)$this->config->get('payment_paymenting_api_secret')); // left empty = keep the saved one
		}

		if ($api_key !== '' && strpos($api_key, 'pk_') !== 0) {
			$json['error']['api_key'] = $this->language->get('error_api_key');
		}

		if ($secret !== '' && strpos($secret, 'sk_') !== 0) {
			$json['error']['api_secret'] = $this->language->get('error_api_secret');
		}

		if ($url === '') {
			$url = Client::DEFAULT_URL;
		} elseif (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
			$json['error']['gateway_url'] = $this->language->get('error_gateway_url');
		}

		if ($expires < 5 || $expires > 1440) {
			$json['error']['expires_in'] = $this->language->get('error_expires_in');
		}

		if (!in_array($lang, self::PAGE_LANGUAGES, true)) {
			$lang = 'auto';
		}

		if (isset($json['error']) && !isset($json['error']['warning'])) {
			$json['error']['warning'] = $this->language->get('error_warning');
		}

		if (!$json) {
			$titles = [];

			foreach ((array)($post['payment_paymenting_title'] ?? []) as $language_id => $title) {
				$titles[(int)$language_id] = substr(trim(strip_tags(html_entity_decode((string)$title, ENT_QUOTES, 'UTF-8'))), 0, 128);
			}

			$this->load->model('setting/setting');

			$this->model_setting_setting->editSetting('payment_paymenting', [
				'payment_paymenting_status'           => !empty($post['payment_paymenting_status']) ? 1 : 0,
				'payment_paymenting_title'            => $titles,
				'payment_paymenting_api_key'          => $api_key,
				'payment_paymenting_api_secret'       => $secret,
				'payment_paymenting_gateway_url'      => $url,
				'payment_paymenting_crypto'           => $crypto,
				'payment_paymenting_expires_in'       => $expires,
				'payment_paymenting_page_language'    => $lang,
				'payment_paymenting_paid_status_id'   => (int)($post['payment_paymenting_paid_status_id'] ?? 0),
				'payment_paymenting_hold_status_id'   => (int)($post['payment_paymenting_hold_status_id'] ?? 0),
				'payment_paymenting_cancel_status_id' => (int)($post['payment_paymenting_cancel_status_id'] ?? 0),
				'payment_paymenting_failed_status_id' => (int)($post['payment_paymenting_failed_status_id'] ?? 0),
				'payment_paymenting_geo_zone_id'      => (int)($post['payment_paymenting_geo_zone_id'] ?? 0),
				'payment_paymenting_sort_order'       => (int)($post['payment_paymenting_sort_order'] ?? 0),
				'payment_paymenting_debug'            => !empty($post['payment_paymenting_debug']) ? 1 : 0
			]);

			// The gateway URL may have changed: read the currency list again.
			$this->cache->delete('paymenting_fiat');

			$json['success'] = $this->language->get('text_success');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Called by Extensions > Payments > Install: table, default settings, cron job.
	 *
	 * @return void
	 */
	public function install(): void {
		if (!$this->user->hasPermission('modify', 'extension/payment')) {
			return;
		}

		$this->load->model(self::ROUTE);

		$this->model_extension_paymenting_payment_paymenting->install();

		$this->load->model('setting/setting');

		if (!$this->model_setting_setting->getSetting('payment_paymenting')) {
			$this->load->model('localisation/order_status');

			$defaults = $this->defaultStatuses($this->model_localisation_order_status->getOrderStatuses());

			$this->model_setting_setting->editSetting('payment_paymenting', [
				'payment_paymenting_status'           => 0,
				'payment_paymenting_title'            => [],
				'payment_paymenting_api_key'          => '',
				'payment_paymenting_api_secret'       => '',
				'payment_paymenting_gateway_url'      => Client::DEFAULT_URL,
				'payment_paymenting_crypto'           => '',
				'payment_paymenting_expires_in'       => 30,
				'payment_paymenting_page_language'    => 'auto',
				'payment_paymenting_paid_status_id'   => $defaults['paid'],
				'payment_paymenting_hold_status_id'   => $defaults['hold'],
				'payment_paymenting_cancel_status_id' => $defaults['cancel'],
				'payment_paymenting_failed_status_id' => $defaults['failed'],
				'payment_paymenting_geo_zone_id'      => 0,
				'payment_paymenting_sort_order'       => 0,
				'payment_paymenting_debug'            => 0
			]);
		}

		// System > Maintenance > Cron Jobs. OpenCart's cycles are hour / day / month.
		if ($this->cronAvailable('addCron') && !$this->getCron()) {
			$this->load->language(self::ROUTE);

			$this->model_setting_cron->addCron(self::CRON_CODE, $this->language->get('text_cron_description'), 'hour', self::ROUTE . '.cron', true);
		}
	}

	/**
	 * Called by Extensions > Payments > Uninstall: table, settings and cron job go.
	 *
	 * @return void
	 */
	public function uninstall(): void {
		if (!$this->user->hasPermission('modify', 'extension/payment')) {
			return;
		}

		$this->load->model(self::ROUTE);

		$this->model_extension_paymenting_payment_paymenting->uninstall();

		$this->load->model('setting/setting');

		$this->model_setting_setting->deleteSetting('payment_paymenting');

		if ($this->cronAvailable('deleteCronByCode')) {
			$this->model_setting_cron->deleteCronByCode(self::CRON_CODE);
		}
	}

	/**
	 * Tab on Sales > Orders > order info (OpenCart calls "<extension route>.order").
	 *
	 * @return string
	 */
	public function order(): string {
		$this->load->language(self::ROUTE);
		$this->load->model(self::ROUTE);

		$order_id = isset($this->request->get['order_id']) ? (int)$this->request->get['order_id'] : 0;
		$payments = $order_id ? $this->model_extension_paymenting_payment_paymenting->getPayments($order_id) : [];
		$url      = $this->gatewayUrl();

		$data['payments'] = [];

		foreach ($payments as $i => $payment) {
			$data['payments'][] = [
				'uuid'       => $payment['uuid'],
				'current'    => $i === 0,
				'status'     => $this->statusLabel((string)$payment['status']),
				'amount'     => rtrim(rtrim(number_format((float)$payment['amount'], 8, '.', ''), '0'), '.') . ' ' . $payment['currency'] . ($payment['crypto'] !== '' ? ' ≈ ' . $payment['crypto'] : ''),
				'received'   => (string)$payment['received'],
				'tx_hash'    => (string)$payment['tx_hash'],
				'checked'    => (int)$payment['checked_at'] ? date('Y-m-d H:i', (int)$payment['checked_at']) : '-',
				'created'    => (string)$payment['created_at'],
				'panel'      => $url . '/payments/' . rawurlencode((string)$payment['uuid']),
				'pay_url'    => (string)$payment['pay_url']
			];
		}

		$data['check'] = $this->url->link(self::ROUTE . '.check', 'user_token=' . $this->session->data['user_token'] . '&order_id=' . $order_id, true);
		$data['can_check'] = $data['payments'] && $this->user->hasPermission('modify', self::ROUTE);

		return $this->load->view(self::ROUTE . '_order', $data);
	}

	/**
	 * "Check now": asks the gateway and applies the answer through the storefront model,
	 * so the result is the same as a webhook (stock, e-mails, history).
	 *
	 * @return void
	 */
	public function check(): void {
		$this->load->language(self::ROUTE);
		$this->load->model(self::ROUTE);

		$json     = [];
		$order_id = isset($this->request->get['order_id']) ? (int)$this->request->get['order_id'] : 0;
		$store_id = $order_id ? $this->model_extension_paymenting_payment_paymenting->getOrderStoreId($order_id) : null;

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$json['error'] = $this->language->get('error_permission');
		} elseif ($store_id === null) {
			$json['error'] = $this->language->get('error_order');
		}

		if (!$json) {
			$this->load->model('setting/store');

			// Same approach as System > Maintenance > Cron Jobs > Run.
			$store = $this->model_setting_store->createStoreInstance($store_id, (string)$this->config->get('config_language'));

			$store->load->model(self::ROUTE);

			$result = $store->get('model_extension_paymenting_payment_paymenting')->refresh($order_id, 0);

			$store->session->destroy();

			if ($result['ok']) {
				$json['success'] = $this->language->get('text_checked');
			} elseif ($result['error'] === 'NO_INVOICE') {
				$json['error'] = $this->language->get('text_no_invoice');
			} else {
				$json['error'] = sprintf($this->language->get('error_check'), $result['error']);
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	// ── Helpers ──────────────────────────────────────────────────

	private function gatewayUrl(): string {
		$url = trim((string)$this->config->get('payment_paymenting_gateway_url'));

		return $url !== '' ? rtrim($url, '/') : Client::DEFAULT_URL;
	}

	private function userAgent(): string {
		return 'Paymenting-OpenCart/1.0.0' . (defined('VERSION') ? ' (OpenCart ' . VERSION . ')' : '') . '; ' . (defined('HTTP_CATALOG') ? HTTP_CATALOG : '');
	}

	/**
	 * Default statuses of a stock install: Processing, store default (Pending), Canceled, Failed.
	 */
	private function defaultStatuses(array $statuses): array {
		$ids     = array_map('intval', array_column($statuses, 'order_status_id'));
		$pending = (int)$this->config->get('config_order_status_id');
		$pick    = function (array $candidates) use ($ids, $pending): int {
			foreach ($candidates as $id) {
				if (in_array((int)$id, $ids, true)) {
					return (int)$id;
				}
			}

			return $pending;
		};

		return [
			'paid'   => $pick(array_merge([2], (array)$this->config->get('config_processing_status'))),
			'hold'   => $pending,
			'cancel' => $pick([7]),
			'failed' => $pick([10, 7])
		];
	}

	/** Whether this OpenCart has the cron model method (4.0.2+). Loads the model when it does. */
	private function cronAvailable(string $method): bool {
		if (!class_exists('\Opencart\Admin\Model\Setting\Cron') || !method_exists('\Opencart\Admin\Model\Setting\Cron', $method)) {
			return false;
		}

		$this->load->model('setting/cron');

		return true;
	}

	private function getCron(): array {
		if (!$this->cronAvailable('getCronByCode')) {
			return [];
		}

		return (array)$this->model_setting_cron->getCronByCode(self::CRON_CODE);
	}

	private function statusLabel(string $status): string {
		$key = 'text_status_' . $status;
		$text = $this->language->get($key);

		return $text !== $key ? $text : ($status !== '' ? $status : '-');
	}
}
