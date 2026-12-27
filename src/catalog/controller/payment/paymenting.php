<?php
/**
 * Paymenting — checkout button, confirm, webhook, return page and cron entry point.
 *
 * Routes (OpenCart 4.0.2+ uses "." before the method):
 *   extension/paymenting/payment/paymenting.confirm  checkout confirm button (JSON)
 *   extension/paymenting/payment/paymenting.webhook  gateway webhook (signed, no session needed)
 *   extension/paymenting/payment/paymenting.back     customer returns from the payment page
 *   extension/paymenting/payment/paymenting.cron     background re-check (OpenCart cron, or the direct URL with key)
 *
 * @package Paymenting
 */
namespace Opencart\Catalog\Controller\Extension\Paymenting\Payment;

use Paymenting\Core\I18n;
use Paymenting\Core\Webhook;

require_once dirname(__DIR__, 3) . '/system/library/paymenting_core/autoload.php';

class Paymenting extends \Opencart\System\Engine\Controller {
	/**
	 * Confirm button on the checkout page.
	 *
	 * @return string
	 */
	public function index(): string {
		$this->load->language('extension/paymenting/payment/paymenting');

		$locale = (string)$this->config->get('config_language');

		$data['text_instruction'] = I18n::t('pay_description', [], $locale);
		$data['button_pay'] = I18n::t('pay_button', [], $locale);
		$data['confirm'] = $this->url->link('extension/paymenting/payment/paymenting.confirm', 'language=' . $locale, true);

		return $this->load->view('extension/paymenting/payment/paymenting', $data);
	}

	/**
	 * Creates the invoice and sends the customer to the payment page.
	 *
	 * @return void
	 */
	public function confirm(): void {
		$this->load->language('extension/paymenting/payment/paymenting');

		$json = [];

		if (!isset($this->session->data['order_id'])) {
			$json['error'] = $this->language->get('error_order');
		}

		if (!isset($this->session->data['payment_method']['code']) || $this->session->data['payment_method']['code'] != 'paymenting.paymenting') {
			$json['error'] = $this->language->get('error_payment_method');
		}

		if (!$json) {
			$this->load->model('extension/paymenting/payment/paymenting');

			$result = $this->model_extension_paymenting_payment_paymenting->createInvoice((int)$this->session->data['order_id']);

			if (!empty($result['paid'])) {
				$json['redirect'] = $this->url->link('checkout/success', 'language=' . $this->config->get('config_language'), true);
			} elseif (!empty($result['redirect'])) {
				$json['redirect'] = $result['redirect'];
			} else {
				$json['error'] = $result['error'] ?? $this->language->get('error_order');
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Gateway webhook: 200 for everything accepted or ignored (so the gateway does not retry),
	 * 401 only for a bad signature, 400 for an unreadable body.
	 *
	 * @return void
	 */
	public function webhook(): void {
		$this->load->model('extension/paymenting/payment/paymenting');

		$model = $this->model_extension_paymenting_payment_paymenting;
		$raw   = (string)file_get_contents('php://input');

		if ($raw === '') {
			$this->respond(400, 'empty body');

			return;
		}

		if (!Webhook::verify($raw, Webhook::header('X-Gateway-Signature'), trim((string)$this->config->get('payment_paymenting_api_secret')))) {
			$model->log('Webhook with an invalid signature rejected.', true);
			$this->respond(401, 'invalid signature');

			return;
		}

		$data = Webhook::parse($raw, Webhook::header('X-Gateway-Event'));

		if ($data === null) {
			$this->respond(400, 'invalid json');

			return;
		}

		$model->log('Webhook: ' . (string)($data['event'] ?? '?') . ' ' . (is_string($data['payment_id'] ?? null) ? $data['payment_id'] : ''));

		// Payment links, donation pages and POS payments are not store orders.
		if (!Webhook::isStorePayment($data)) {
			$this->respond(200, 'ignored');

			return;
		}

		$order_id = $model->findOrderId($data);

		if (!$order_id) {
			$model->log('No order for webhook (order_id ' . json_encode($data['order_id'] ?? null) . ').');
			$this->respond(200, 'order not found');

			return;
		}

		$model->apply($order_id, $data);

		$this->respond(200, 'ok');
	}

	/**
	 * The customer comes back from the payment page: re-check (at most every 15 s per order),
	 * then go to the success page when paid, or show where the payment stands.
	 *
	 * @return void
	 */
	public function back(): void {
		$this->load->language('extension/paymenting/payment/paymenting');
		$this->load->model('extension/paymenting/payment/paymenting');
		$this->load->model('checkout/order');

		$model    = $this->model_extension_paymenting_payment_paymenting;
		$locale   = (string)$this->config->get('config_language');
		$order_id = isset($this->request->get['order_id']) ? (int)$this->request->get['order_id'] : 0;
		$token    = isset($this->request->get['token']) ? (string)$this->request->get['token'] : '';
		$order    = $order_id ? $this->model_checkout_order->getOrder($order_id) : [];

		if (!$order || !$model->hasKeys() || !hash_equals($model->returnToken($order_id), $token)) {
			$this->response->redirect($this->url->link('common/home', 'language=' . $locale, true));

			return;
		}

		if (!$model->isPaid($order)) {
			$model->refresh($order_id, 15);
			$order = $this->model_checkout_order->getOrder($order_id);
		}

		if ($model->isPaid($order)) {
			$this->response->redirect($this->url->link('checkout/success', 'language=' . $locale, true));

			return;
		}

		$current = $model->getCurrent($order_id);
		$status  = $current ? (string)$current['status'] : '';
		$closed  = in_array((int)$order['order_status_id'], [(int)($this->config->get('payment_paymenting_cancel_status_id') ?: 7), (int)($this->config->get('payment_paymenting_failed_status_id') ?: 10)], true)
			|| in_array($status, ['expired', 'failed', 'refunded'], true);

		if ($closed) {
			$key = 'status_expired';
		} elseif (in_array($status, ['confirming', 'late'], true)) {
			$key = 'status_confirming';
		} elseif ($status === 'underpaid') {
			$key = 'status_underpaid';
		} else {
			$key = 'status_waiting';
		}

		$this->document->setTitle($this->language->get('heading_status'));

		$data['heading_title'] = $this->language->get('heading_status');
		$data['message'] = I18n::t($key, [], $locale);
		$data['order_id'] = $order_id;
		$data['text_order'] = sprintf($this->language->get('text_order'), $order_id);
		$data['button_back_to_payment'] = I18n::t('back_to_payment', [], $locale);
		$data['button_refresh'] = $this->language->get('button_refresh');
		$data['button_pay_again'] = $this->language->get('button_pay_again');
		$data['pay_url'] = (!$closed && $key !== 'status_confirming' && $current && $current['pay_url'] !== '') ? (string)$current['pay_url'] : '';
		$data['refresh'] = $closed ? '' : $this->url->link('extension/paymenting/payment/paymenting.back', 'language=' . $locale . '&order_id=' . $order_id . '&token=' . $token, true);
		$data['pay_again'] = $closed ? $this->url->link('checkout/checkout', 'language=' . $locale, true) : '';

		$data['breadcrumbs'] = [
			[
				'text' => $this->language->get('text_home'),
				'href' => $this->url->link('common/home', 'language=' . $locale, true)
			],
			[
				'text' => $this->language->get('heading_status'),
				'href' => $data['refresh'] ?: $this->url->link('common/home', 'language=' . $locale, true)
			]
		];

		$data['column_left'] = $this->load->controller('common/column_left');
		$data['column_right'] = $this->load->controller('common/column_right');
		$data['content_top'] = $this->load->controller('common/content_top');
		$data['content_bottom'] = $this->load->controller('common/content_bottom');
		$data['footer'] = $this->load->controller('common/footer');
		$data['header'] = $this->load->controller('common/header');

		$this->response->setOutput($this->load->view('extension/paymenting/payment/paymenting_status', $data));
	}

	/**
	 * Background re-check. OpenCart's cron runner calls it with the cron row; called by URL
	 * (no arguments) it needs ?key=… shown on the extension's settings page.
	 *
	 * @param int    $cron_id
	 * @param string $code
	 * @param string $cycle
	 * @param string $date_added
	 * @param string $date_modified
	 *
	 * @return void
	 */
	public function cron(int $cron_id = 0, string $code = '', string $cycle = '', string $date_added = '', string $date_modified = ''): void {
		$this->load->model('extension/paymenting/payment/paymenting');

		$model = $this->model_extension_paymenting_payment_paymenting;

		if (!$cron_id) {
			$key = isset($this->request->get['key']) ? (string)$this->request->get['key'] : '';

			if (!$model->hasKeys() || !hash_equals($model->cronKey(), $key)) {
				$this->respond(403, 'forbidden');

				return;
			}
		}

		$checked = $model->runCron();

		if (!$cron_id) {
			$this->respond(200, 'checked ' . $checked);
		}
	}

	/**
	 * Short JSON answer with an HTTP status.
	 */
	private function respond(int $code, string $message): void {
		http_response_code($code);

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode(['status' => $message]));
	}
}
