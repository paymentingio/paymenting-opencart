<?php
/**
 * Paymenting — invoice table.
 *
 * @package Paymenting
 */
namespace Opencart\Admin\Model\Extension\Paymenting\Payment;

class Paymenting extends \Opencart\System\Engine\Model {
	/**
	 * One row per gateway invoice (uuid); the latest row of an order is its current invoice.
	 * expires_at / checked_at are Unix timestamps.
	 *
	 * @return void
	 */
	public function install(): void {
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "paymenting_payment` (
			`paymenting_payment_id` INT(11) NOT NULL AUTO_INCREMENT,
			`order_id` INT(11) NOT NULL,
			`uuid` VARCHAR(64) NOT NULL,
			`amount` DECIMAL(20,8) NOT NULL DEFAULT '0.00000000',
			`currency` VARCHAR(10) NOT NULL DEFAULT '',
			`status` VARCHAR(32) NOT NULL DEFAULT '',
			`state` VARCHAR(255) NOT NULL DEFAULT '',
			`pay_url` VARCHAR(512) NOT NULL DEFAULT '',
			`tx_hash` VARCHAR(255) NOT NULL DEFAULT '',
			`crypto` VARCHAR(64) NOT NULL DEFAULT '',
			`received` VARCHAR(64) NOT NULL DEFAULT '',
			`expires_at` INT(11) NOT NULL DEFAULT '0',
			`checked_at` INT(11) NOT NULL DEFAULT '0',
			`created_at` DATETIME NOT NULL,
			PRIMARY KEY (`paymenting_payment_id`),
			UNIQUE KEY `uuid` (`uuid`),
			KEY `order_id` (`order_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
	}

	/**
	 * @return void
	 */
	public function uninstall(): void {
		$this->db->query("DROP TABLE IF EXISTS `" . DB_PREFIX . "paymenting_payment`");
	}

	/**
	 * Every invoice of an order, newest first.
	 *
	 * @param int $order_id
	 *
	 * @return array
	 */
	public function getPayments(int $order_id): array {
		return $this->db->query("SELECT * FROM `" . DB_PREFIX . "paymenting_payment` WHERE `order_id` = '" . (int)$order_id . "' ORDER BY `paymenting_payment_id` DESC")->rows;
	}

	/**
	 * @param int $order_id
	 *
	 * @return int|null null when the order does not exist
	 */
	public function getOrderStoreId(int $order_id): ?int {
		$query = $this->db->query("SELECT `store_id` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . (int)$order_id . "'");

		return $query->num_rows ? (int)$query->row['store_id'] : null;
	}
}
