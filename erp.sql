-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1:3307
-- Generation Time: Nov 30, 2026 at 10:14 AM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12
SET
  SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";

START TRANSACTION;

SET
  time_zone = "+00:00";

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;

/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;

/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;

/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `erp`
--
-- --------------------------------------------------------
--
-- Table structure for table `approval_requests`
--
CREATE TABLE
  `approval_requests` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `branch_id` bigint (20) UNSIGNED NOT NULL,
    `request_type` enum (
      'sales_cancel',
      'sales_return',
      'stock_adjustment',
      'expense',
      'purchase_cancel',
      'purchase_return',
      'fund_transfer',
      'discount_override'
    ) NOT NULL DEFAULT 'sales_cancel',
    `entity_type` varchar(40) NOT NULL,
    `entity_id` bigint (20) UNSIGNED NOT NULL,
    `requested_by` bigint (20) UNSIGNED NOT NULL,
    `requested_at` datetime NOT NULL,
    `reason` varchar(255) DEFAULT NULL,
    `status` enum ('pending', 'approved', 'rejected', 'withdrawn') NOT NULL DEFAULT 'pending',
    `decided_by` bigint (20) UNSIGNED DEFAULT NULL,
    `decided_at` datetime DEFAULT NULL,
    `decision_note` varchar(255) DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `audit_logs`
--
CREATE TABLE
  `audit_logs` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `user_id` bigint (20) UNSIGNED DEFAULT NULL,
    `branch_id` bigint (20) UNSIGNED DEFAULT NULL,
    `action` varchar(40) NOT NULL,
    `entity_type` varchar(40) DEFAULT NULL,
    `entity_id` bigint (20) UNSIGNED DEFAULT NULL,
    `old_values` longtext CHARACTER
    SET
      utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid (`old_values`)),
      `new_values` longtext CHARACTER
    SET
      utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid (`new_values`)),
      `ip_address` varchar(45) DEFAULT NULL,
      `user_agent` varchar(255) DEFAULT NULL,
      `created_at` datetime NOT NULL DEFAULT current_timestamp()
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `branches`
--
CREATE TABLE
  `branches` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `code` varchar(10) NOT NULL,
    `name` varchar(120) NOT NULL,
    `address` varchar(255) DEFAULT NULL,
    `city` varchar(80) DEFAULT NULL,
    `phone` varchar(30) DEFAULT NULL,
    `phone2` varchar(30) DEFAULT NULL,
    `zaad_merchant_no` varchar(30) DEFAULT NULL,
    `edahab_merchant_no` varchar(30) DEFAULT NULL,
    `receipt_header` varchar(300) DEFAULT NULL,
    `receipt_footer` varchar(300) DEFAULT NULL,
    `is_head_office` tinyint (1) NOT NULL DEFAULT 0,
    `status` enum ('active', 'inactive') NOT NULL DEFAULT 'active',
    `opened_on` date DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

--
-- Dumping data for table `branches`
--
INSERT INTO
  `branches` (
    `id`,
    `code`,
    `name`,
    `address`,
    `city`,
    `phone`,
    `phone2`,
    `zaad_merchant_no`,
    `edahab_merchant_no`,
    `receipt_header`,
    `receipt_footer`,
    `is_head_office`,
    `status`,
    `opened_on`,
    `created_at`,
    `updated_at`,
    `created_by`,
    `updated_by`
  )
VALUES
  (
    1,
    'BRM',
    'Boorama Branch',
    NULL,
    'Boorama',
    NULL,
    NULL,
    NULL,
    NULL,
    NULL,
    NULL,
    1,
    'active',
    NULL,
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  );

-- --------------------------------------------------------
--
-- Table structure for table `branch_products`
--
CREATE TABLE
  `branch_products` (
    `branch_id` bigint (20) UNSIGNED NOT NULL,
    `product_id` bigint (20) UNSIGNED NOT NULL,
    `retail_price_override` decimal(14, 2) DEFAULT NULL,
    `wholesale_price_override` decimal(14, 2) DEFAULT NULL,
    `reorder_level` decimal(14, 3) NOT NULL DEFAULT 0.000,
    `is_active` tinyint (1) NOT NULL DEFAULT 1,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `brands`
--
CREATE TABLE
  `brands` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `name` varchar(80) NOT NULL,
    `status` enum ('active', 'inactive') NOT NULL DEFAULT 'active',
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `categories`
--
CREATE TABLE
  `categories` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `parent_id` bigint (20) UNSIGNED DEFAULT NULL,
    `name` varchar(80) NOT NULL,
    `icon_key` varchar(40) DEFAULT NULL,
    `is_serialized_default` tinyint (1) NOT NULL DEFAULT 0,
    `sort_order` tinyint (3) UNSIGNED NOT NULL DEFAULT 0,
    `status` enum ('active', 'inactive') NOT NULL DEFAULT 'active',
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

--
-- Dumping data for table `categories`
--
INSERT INTO
  `categories` (
    `id`,
    `parent_id`,
    `name`,
    `icon_key`,
    `is_serialized_default`,
    `sort_order`,
    `status`,
    `created_at`,
    `updated_at`,
    `created_by`,
    `updated_by`
  )
VALUES
  (
    1,
    NULL,
    'Mobiles',
    NULL,
    0,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    2,
    NULL,
    'Laptops',
    NULL,
    0,
    2,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    3,
    NULL,
    'Accessories',
    NULL,
    0,
    3,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    4,
    1,
    'Mobile',
    NULL,
    0,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    5,
    1,
    'Tablet',
    NULL,
    0,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    6,
    1,
    'Mobile Part',
    NULL,
    0,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    7,
    2,
    'Laptop',
    NULL,
    0,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    8,
    2,
    'Laptop Part',
    NULL,
    0,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    9,
    2,
    'Laptop Charger',
    NULL,
    0,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    10,
    3,
    'Charger',
    NULL,
    0,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    11,
    3,
    'USB',
    NULL,
    0,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    12,
    3,
    'Watches',
    NULL,
    0,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    13,
    3,
    'Airpods',
    NULL,
    0,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    14,
    3,
    'Cover',
    NULL,
    0,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    15,
    3,
    'Cover Glass',
    NULL,
    0,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  );

-- --------------------------------------------------------
--
-- Table structure for table `company_settings`
--
CREATE TABLE
  `company_settings` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `company_name` varchar(150) NOT NULL,
    `legal_name` varchar(150) DEFAULT NULL,
    `tagline` varchar(200) DEFAULT NULL,
    `logo_path` varchar(255) DEFAULT NULL,
    `primary_phone` varchar(30) DEFAULT NULL,
    `secondary_phone` varchar(30) DEFAULT NULL,
    `base_currency` varchar(3) NOT NULL DEFAULT 'USD',
    `timezone` varchar(40) NOT NULL DEFAULT 'Africa/Mogadishu',
    `technician_cost_mode` enum ('accrue', 'off_books') NOT NULL DEFAULT 'accrue',
    `allow_negative_stock` tinyint (1) NOT NULL DEFAULT 0,
    `walk_in_customer_id` bigint (20) UNSIGNED DEFAULT NULL,
    `receipt_footer` varchar(300) DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL
  );

--
-- Dumping data for table `company_settings`
--
INSERT INTO
  `company_settings` (
    `id`,
    `company_name`,
    `legal_name`,
    `tagline`,
    `logo_path`,
    `primary_phone`,
    `secondary_phone`,
    `base_currency`,
    `timezone`,
    `technician_cost_mode`,
    `allow_negative_stock`,
    `walk_in_customer_id`,
    `receipt_footer`,
    `created_at`,
    `updated_at`,
    `created_by`,
    `updated_by`
  )
VALUES
  (
    1,
    'CAALAMI ELECTRONICS',
    NULL,
    'Hoyga Qalabka Elektaroonigga ah & Qalabka Casriga ah',
    NULL,
    '634547497',
    '0634515815',
    'USD',
    'Africa/Mogadishu',
    'accrue',
    0,
    1,
    NULL,
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  );

-- --------------------------------------------------------
--
-- Table structure for table `customers`
--
CREATE TABLE
  `customers` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `code` varchar(20) NOT NULL,
    `name` varchar(150) NOT NULL,
    `phone` varchar(30) DEFAULT NULL,
    `phone_normalized` varchar(20) DEFAULT NULL,
    `address` varchar(255) DEFAULT NULL,
    `description` text DEFAULT NULL,
    `is_walk_in` tinyint (1) NOT NULL DEFAULT 0,
    `credit_limit` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `opening_balance` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `current_balance` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `home_branch_id` bigint (20) UNSIGNED DEFAULT NULL,
    `linked_supplier_id` bigint (20) UNSIGNED DEFAULT NULL,
    `status` enum ('active', 'inactive', 'blocked') NOT NULL DEFAULT 'active',
    `legacy_ref` varchar(40) DEFAULT NULL,
    `deleted_at` datetime DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

--
-- Dumping data for table `customers`
--
INSERT INTO
  `customers` (
    `id`,
    `code`,
    `name`,
    `phone`,
    `phone_normalized`,
    `address`,
    `description`,
    `is_walk_in`,
    `credit_limit`,
    `opening_balance`,
    `current_balance`,
    `home_branch_id`,
    `linked_supplier_id`,
    `status`,
    `legacy_ref`,
    `deleted_at`,
    `created_at`,
    `updated_at`,
    `created_by`,
    `updated_by`
  )
VALUES
  (
    1,
    'WALKIN',
    'Walk-In-Customer',
    NULL,
    NULL,
    NULL,
    NULL,
    1,
    0.00,
    0.00,
    0.00,
    1,
    NULL,
    'active',
    NULL,
    NULL,
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  );

-- --------------------------------------------------------
--
-- Table structure for table `customer_payments`
--
CREATE TABLE
  `customer_payments` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `payment_no` varchar(30) NOT NULL,
    `branch_id` bigint (20) UNSIGNED NOT NULL,
    `customer_id` bigint (20) UNSIGNED NOT NULL,
    `payment_date` date NOT NULL,
    `direction` enum ('in', 'out') NOT NULL DEFAULT 'in',
    `purpose` enum (
      'sale',
      'debt_collection',
      'repair_deposit',
      'refund',
      'trade_in_credit'
    ) NOT NULL DEFAULT 'sale',
    `sale_id` bigint (20) UNSIGNED DEFAULT NULL,
    `repair_job_id` bigint (20) UNSIGNED DEFAULT NULL,
    `sales_return_id` bigint (20) UNSIGNED DEFAULT NULL,
    `exchange_id` bigint (20) UNSIGNED DEFAULT NULL,
    `payment_method_id` bigint (20) UNSIGNED NOT NULL,
    `financial_account_id` bigint (20) UNSIGNED DEFAULT NULL,
    `amount` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `discount_amount` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `previous_balance` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `balance_after` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `reference_no` varchar(60) DEFAULT NULL,
    `notes` varchar(255) DEFAULT NULL,
    `status` enum ('posted', 'voided') NOT NULL DEFAULT 'posted',
    `voided_by` bigint (20) UNSIGNED DEFAULT NULL,
    `voided_at` datetime DEFAULT NULL,
    `void_reason` varchar(255) DEFAULT NULL,
    `journal_entry_id` bigint (20) UNSIGNED DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL,
    `request_uuid` char(36) DEFAULT NULL
  );

-- --------------------------------------------------------
--
-- Table structure for table `day_closings`
--
CREATE TABLE
  `day_closings` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `branch_id` bigint (20) UNSIGNED NOT NULL,
    `financial_account_id` bigint (20) UNSIGNED NOT NULL,
    `closing_date` date NOT NULL,
    `opening_balance` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `expected_balance` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `counted_balance` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `difference` decimal(14, 2) GENERATED ALWAYS AS (`counted_balance`) STORED,
    `status` enum ('closed', 'reopened') NOT NULL DEFAULT 'closed',
    `closed_by` bigint (20) UNSIGNED NOT NULL,
    `closed_at` datetime NOT NULL,
    `notes` varchar(255) DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `device_intakes`
--
CREATE TABLE
  `device_intakes` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `intake_no` varchar(30) NOT NULL,
    `branch_id` bigint (20) UNSIGNED NOT NULL,
    `warehouse_id` bigint (20) UNSIGNED NOT NULL,
    `intake_type` enum ('cash_buyback', 'trade_in') NOT NULL DEFAULT 'cash_buyback',
    `customer_id` bigint (20) UNSIGNED NOT NULL,
    `product_id` bigint (20) UNSIGNED NOT NULL,
    `inventory_unit_id` bigint (20) UNSIGNED DEFAULT NULL,
    `intake_date` date NOT NULL,
    `seller_id_doc_no` varchar(40) DEFAULT NULL,
    `condition_notes` text DEFAULT NULL,
    `initial_cost` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `maintenance_cost` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `total_cost` decimal(14, 2) GENERATED ALWAYS AS (`initial_cost`) STORED,
    `resale_retail_price` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `resale_wholesale_price` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `warranty_months` tinyint (3) UNSIGNED NOT NULL DEFAULT 0,
    `payment_method_id` bigint (20) UNSIGNED DEFAULT NULL,
    `financial_account_id` bigint (20) UNSIGNED DEFAULT NULL,
    `status` enum (
      'registered',
      'in_refurbishment',
      'ready_for_sale',
      'sold',
      'cancelled'
    ) NOT NULL DEFAULT 'registered',
    `journal_entry_id` bigint (20) UNSIGNED DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL,
    `request_uuid` char(36) DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `document_sequences`
--
CREATE TABLE
  `document_sequences` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `branch_id` bigint (20) UNSIGNED NOT NULL,
    `doc_type` varchar(30) NOT NULL,
    `period_key` varchar(8) NOT NULL DEFAULT '',
    `last_number` int (10) UNSIGNED NOT NULL DEFAULT 0,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `exchanges`
--
CREATE TABLE
  `exchanges` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `exchange_no` varchar(30) NOT NULL,
    `branch_id` bigint (20) UNSIGNED NOT NULL,
    `customer_id` bigint (20) UNSIGNED NOT NULL,
    `exchange_date` date NOT NULL,
    `intake_id` bigint (20) UNSIGNED NOT NULL,
    `sale_id` bigint (20) UNSIGNED NOT NULL,
    `old_value` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `new_product_price` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `difference_amount` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `settlement` enum ('customer_pays', 'store_refunds', 'even') NOT NULL DEFAULT 'customer_pays',
    `status` enum ('completed', 'cancelled') NOT NULL DEFAULT 'completed',
    `journal_entry_id` bigint (20) UNSIGNED DEFAULT NULL,
    `reversal_journal_entry_id` bigint (20) UNSIGNED DEFAULT NULL,
    `cancelled_by` bigint (20) UNSIGNED DEFAULT NULL,
    `cancelled_at` datetime DEFAULT NULL,
    `cancel_reason` varchar(255) DEFAULT NULL,
    `notes` varchar(500) DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `expenses`
--
CREATE TABLE
  `expenses` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `expense_no` varchar(30) NOT NULL,
    `branch_id` bigint (20) UNSIGNED NOT NULL,
    `expense_category_id` bigint (20) UNSIGNED NOT NULL,
    `expense_date` date NOT NULL,
    `amount` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `payment_method_id` bigint (20) UNSIGNED NOT NULL,
    `financial_account_id` bigint (20) UNSIGNED NOT NULL,
    `payee` varchar(120) DEFAULT NULL,
    `description` varchar(500) NOT NULL,
    `receipt_path` varchar(255) DEFAULT NULL,
    `status` enum (
      'posted',
      'pending_approval',
      'rejected',
      'voided'
    ) NOT NULL DEFAULT 'posted',
    `approved_by` bigint (20) UNSIGNED DEFAULT NULL,
    `approved_at` datetime DEFAULT NULL,
    `voided_by` bigint (20) UNSIGNED DEFAULT NULL,
    `voided_at` datetime DEFAULT NULL,
    `void_reason` varchar(255) DEFAULT NULL,
    `journal_entry_id` bigint (20) UNSIGNED DEFAULT NULL,
    `legacy_ref` varchar(40) DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL,
    `request_uuid` char(36) DEFAULT NULL
  );

-- --------------------------------------------------------
--
-- Table structure for table `expense_categories`
--
CREATE TABLE
  `expense_categories` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `name` varchar(100) NOT NULL,
    `classification` enum (
      'operating_expense',
      'payroll',
      'owner_drawing',
      'staff_advance'
    ) NOT NULL DEFAULT 'operating_expense',
    `gl_account_id` bigint (20) UNSIGNED NOT NULL,
    `status` enum ('active', 'inactive') NOT NULL DEFAULT 'active',
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

--
-- Dumping data for table `expense_categories`
--
INSERT INTO
  `expense_categories` (
    `id`,
    `name`,
    `classification`,
    `gl_account_id`,
    `status`,
    `created_at`,
    `updated_at`,
    `created_by`,
    `updated_by`
  )
VALUES
  (
    1,
    'Rent',
    'operating_expense',
    29,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    2,
    'Electricity / Water / Internet',
    'operating_expense',
    30,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    3,
    'Transport',
    'operating_expense',
    32,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    4,
    'System & IT Fees',
    'operating_expense',
    34,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    5,
    'Supplies & Maintenance',
    'operating_expense',
    35,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    6,
    'Salaries & Wages',
    'payroll',
    31,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    7,
    'Staff Advance',
    'staff_advance',
    14,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    8,
    'Owner Drawing',
    'owner_drawing',
    21,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    9,
    'Other Expense',
    'operating_expense',
    38,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  );

-- --------------------------------------------------------
--
-- Table structure for table `financial_accounts`
--
CREATE TABLE
  `financial_accounts` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `branch_id` bigint (20) UNSIGNED DEFAULT NULL,
    `payment_method_id` bigint (20) UNSIGNED NOT NULL,
    `account_type` enum ('cash', 'bank', 'mobile_wallet') NOT NULL DEFAULT 'cash',
    `name` varchar(100) NOT NULL,
    `bank_name` varchar(100) DEFAULT NULL,
    `account_no` varchar(50) DEFAULT NULL,
    `account_name` varchar(100) DEFAULT NULL,
    `merchant_no` varchar(30) DEFAULT NULL,
    `gl_account_id` bigint (20) UNSIGNED NOT NULL,
    `opening_balance` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `current_balance` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `is_main` tinyint (1) NOT NULL DEFAULT 0,
    `status` enum ('active', 'inactive', 'closed') NOT NULL DEFAULT 'active',
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

--
-- Dumping data for table `financial_accounts`
--
INSERT INTO
  `financial_accounts` (
    `id`,
    `branch_id`,
    `payment_method_id`,
    `account_type`,
    `name`,
    `bank_name`,
    `account_no`,
    `account_name`,
    `merchant_no`,
    `gl_account_id`,
    `opening_balance`,
    `current_balance`,
    `is_main`,
    `status`,
    `created_at`,
    `updated_at`,
    `created_by`,
    `updated_by`
  )
VALUES
  (
    1,
    1,
    1,
    'cash',
    'Cash On Hand - Boorama',
    NULL,
    NULL,
    NULL,
    NULL,
    7,
    0.00,
    0.00,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    2,
    1,
    2,
    'mobile_wallet',
    'Zaad Services - Boorama',
    NULL,
    NULL,
    NULL,
    NULL,
    9,
    0.00,
    0.00,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    3,
    1,
    3,
    'mobile_wallet',
    'E-Dahab - Boorama',
    NULL,
    NULL,
    NULL,
    NULL,
    9,
    0.00,
    0.00,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  );

-- --------------------------------------------------------
--
-- Table structure for table `fund_transfers`
--
CREATE TABLE
  `fund_transfers` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `transfer_no` varchar(30) NOT NULL,
    `branch_id` bigint (20) UNSIGNED NOT NULL,
    `transfer_type` enum ('deposit', 'withdrawal', 'transfer') NOT NULL DEFAULT 'deposit',
    `from_account_id` bigint (20) UNSIGNED NOT NULL,
    `to_account_id` bigint (20) UNSIGNED NOT NULL,
    `amount` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `transfer_date` date NOT NULL,
    `reference_no` varchar(60) DEFAULT NULL,
    `handled_by_user_id` bigint (20) UNSIGNED NOT NULL,
    `description` varchar(500) DEFAULT NULL,
    `from_balance_after` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `to_balance_after` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `status` enum ('posted', 'pending_approval', 'voided') NOT NULL DEFAULT 'posted',
    `voided_by` bigint (20) UNSIGNED DEFAULT NULL,
    `voided_at` datetime DEFAULT NULL,
    `void_reason` varchar(255) DEFAULT NULL,
    `journal_entry_id` bigint (20) UNSIGNED DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL,
    `request_uuid` char(36) DEFAULT NULL
  );

-- --------------------------------------------------------
--
-- Table structure for table `gl_accounts`
--
CREATE TABLE
  `gl_accounts` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `code` varchar(10) NOT NULL,
    `name` varchar(100) NOT NULL,
    `account_type` enum (
      'asset',
      'liability',
      'equity',
      'revenue',
      'cogs',
      'expense'
    ) NOT NULL DEFAULT 'asset',
    `normal_balance` enum ('debit', 'credit') NOT NULL DEFAULT 'debit',
    `parent_id` bigint (20) UNSIGNED DEFAULT NULL,
    `is_system` tinyint (1) NOT NULL DEFAULT 0,
    `is_postable` tinyint (1) NOT NULL DEFAULT 1,
    `status` enum ('active', 'inactive') NOT NULL DEFAULT 'active',
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

--
-- Dumping data for table `gl_accounts`
--
INSERT INTO
  `gl_accounts` (
    `id`,
    `code`,
    `name`,
    `account_type`,
    `normal_balance`,
    `parent_id`,
    `is_system`,
    `is_postable`,
    `status`,
    `created_at`,
    `updated_at`,
    `created_by`,
    `updated_by`
  )
VALUES
  (
    1,
    '1000',
    'Assets',
    'asset',
    'debit',
    NULL,
    1,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    2,
    '2000',
    'Liabilities',
    'liability',
    'credit',
    NULL,
    1,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    3,
    '3000',
    'Equity',
    'equity',
    'credit',
    NULL,
    1,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    4,
    '4000',
    'Revenue',
    'revenue',
    'credit',
    NULL,
    1,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    5,
    '5000',
    'Cost of Goods Sold',
    'cogs',
    'debit',
    NULL,
    1,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    6,
    '6000',
    'Operating Expenses',
    'expense',
    'debit',
    NULL,
    1,
    0,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    7,
    '1010',
    'Cash on Hand',
    'asset',
    'debit',
    1,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    8,
    '1020',
    'Bank Accounts',
    'asset',
    'debit',
    1,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    9,
    '1030',
    'Mobile Wallets (Zaad / eDahab)',
    'asset',
    'debit',
    1,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    10,
    '1100',
    'Accounts Receivable - Customers',
    'asset',
    'debit',
    1,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    11,
    '1200',
    'Inventory - Merchandise',
    'asset',
    'debit',
    1,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    12,
    '1210',
    'Inventory - Used & Trade-in Devices',
    'asset',
    'debit',
    1,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    13,
    '1220',
    'Inventory in Transit',
    'asset',
    'debit',
    1,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    14,
    '1300',
    'Staff Advances Receivable',
    'asset',
    'debit',
    1,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    15,
    '2010',
    'Accounts Payable - Suppliers (Short Term)',
    'liability',
    'credit',
    2,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    16,
    '2020',
    'Accounts Payable - Suppliers (Long Term)',
    'liability',
    'credit',
    2,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    17,
    '2030',
    'Technician Payable',
    'liability',
    'credit',
    2,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    18,
    '2040',
    'Other Payables',
    'liability',
    'credit',
    2,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    19,
    '3010',
    'Owner Capital',
    'equity',
    'credit',
    3,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    20,
    '3020',
    'Retained Earnings',
    'equity',
    'credit',
    3,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    21,
    '3030',
    'Owner Drawings',
    'equity',
    'debit',
    3,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    22,
    '4010',
    'Sales Revenue',
    'revenue',
    'credit',
    4,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    23,
    '4020',
    'Repair Service Revenue',
    'revenue',
    'credit',
    4,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    24,
    '4030',
    'Sales Discounts Given',
    'revenue',
    'debit',
    4,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    25,
    '4040',
    'Purchase Discounts Received',
    'revenue',
    'credit',
    4,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    26,
    '4050',
    'Other Income',
    'revenue',
    'credit',
    4,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    27,
    '5010',
    'COGS - Merchandise',
    'cogs',
    'debit',
    5,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    28,
    '5020',
    'Inventory Write-offs & Shortages',
    'cogs',
    'debit',
    5,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    29,
    '6010',
    'Rent',
    'expense',
    'debit',
    6,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    30,
    '6020',
    'Utilities',
    'expense',
    'debit',
    6,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    31,
    '6030',
    'Salaries & Wages',
    'expense',
    'debit',
    6,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    32,
    '6040',
    'Transport',
    'expense',
    'debit',
    6,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    33,
    '6050',
    'Technician Commissions',
    'expense',
    'debit',
    6,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    34,
    '6060',
    'System & IT Fees',
    'expense',
    'debit',
    6,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    35,
    '6070',
    'Supplies & Maintenance',
    'expense',
    'debit',
    6,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    36,
    '6080',
    'Customer Settlement Discounts',
    'expense',
    'debit',
    6,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    37,
    '6090',
    'Cash Over / Short',
    'expense',
    'debit',
    6,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  ),
  (
    38,
    '6099',
    'Other Expenses',
    'expense',
    'debit',
    6,
    1,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37',
    NULL,
    NULL
  );

-- --------------------------------------------------------
--
-- Table structure for table `import_batches`
--
CREATE TABLE
  `import_batches` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `branch_id` bigint (20) UNSIGNED NOT NULL,
    `import_type` enum (
      'products',
      'customers',
      'suppliers',
      'opening_stock'
    ) NOT NULL DEFAULT 'products',
    `file_name` varchar(255) NOT NULL,
    `file_hash` varchar(64) NOT NULL,
    `total_rows` int (10) UNSIGNED NOT NULL DEFAULT 0,
    `success_rows` int (10) UNSIGNED NOT NULL DEFAULT 0,
    `failed_rows` int (10) UNSIGNED NOT NULL DEFAULT 0,
    `status` enum ('uploaded', 'validated', 'committed', 'failed') NOT NULL DEFAULT 'uploaded',
    `error_report` longtext CHARACTER
    SET
      utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid (`error_report`)),
      `created_at` datetime NOT NULL DEFAULT current_timestamp(),
      `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
      `created_by` bigint (20) UNSIGNED DEFAULT NULL,
      `updated_by` bigint (20) UNSIGNED DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `inventory_units`
--
CREATE TABLE
  `inventory_units` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `product_id` bigint (20) UNSIGNED NOT NULL,
    `serial_no` varchar(40) NOT NULL,
    `secondary_serial` varchar(40) DEFAULT NULL,
    `branch_id` bigint (20) UNSIGNED DEFAULT NULL,
    `warehouse_id` bigint (20) UNSIGNED DEFAULT NULL,
    `status` enum (
      'in_stock',
      'in_transit',
      'sold',
      'returned_to_supplier',
      'written_off'
    ) NOT NULL DEFAULT 'in_stock',
    `unit_cost` decimal(14, 4) NOT NULL DEFAULT 0.0000,
    `acquired_via` enum (
      'purchase',
      'cash_buyback',
      'trade_in',
      'transfer',
      'opening'
    ) NOT NULL DEFAULT 'purchase',
    `acquired_on` date NOT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `journal_entries`
--
CREATE TABLE
  `journal_entries` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `entry_no` varchar(30) NOT NULL,
    `branch_id` bigint (20) UNSIGNED NOT NULL,
    `entry_date` date NOT NULL,
    `source_type` varchar(30) NOT NULL,
    `source_id` bigint (20) UNSIGNED NOT NULL,
    `description` varchar(255) NOT NULL,
    `status` enum ('posted', 'reversed') NOT NULL DEFAULT 'posted',
    `reversal_of_id` bigint (20) UNSIGNED DEFAULT NULL,
    `total_amount` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `journal_lines`
--
CREATE TABLE
  `journal_lines` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `journal_entry_id` bigint (20) UNSIGNED NOT NULL,
    `line_no` smallint (5) UNSIGNED NOT NULL,
    `gl_account_id` bigint (20) UNSIGNED NOT NULL,
    `branch_id` bigint (20) UNSIGNED NOT NULL,
    `financial_account_id` bigint (20) UNSIGNED DEFAULT NULL,
    `customer_id` bigint (20) UNSIGNED DEFAULT NULL,
    `supplier_id` bigint (20) UNSIGNED DEFAULT NULL,
    `technician_id` bigint (20) UNSIGNED DEFAULT NULL,
    `debit` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `credit` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `memo` varchar(200) DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp()
  );

-- --------------------------------------------------------
--
-- Table structure for table `payment_allocations`
--
CREATE TABLE
  `payment_allocations` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `payment_id` bigint (20) UNSIGNED NOT NULL,
    `sale_id` bigint (20) UNSIGNED NOT NULL,
    `amount` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `payment_methods`
--
CREATE TABLE
  `payment_methods` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `code` varchar(30) NOT NULL,
    `name` varchar(60) NOT NULL,
    `method_type` enum ('cash', 'Zaad', 'Edahab', 'Sotelco') NOT NULL DEFAULT 'cash',
    `requires_reference` tinyint (1) NOT NULL DEFAULT 0,
    `sort_order` tinyint (3) UNSIGNED NOT NULL DEFAULT 0,
    `status` enum ('active', 'inactive') NOT NULL DEFAULT 'active',
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

--
-- Dumping data for table `payment_methods`
--
INSERT INTO
  `payment_methods` (
    `id`,
    `code`,
    `name`,
    `method_type`,
    `requires_reference`,
    `sort_order`,
    `status`,
    `created_at`,
    `updated_at`
  )
VALUES
  (
    1,
    'cash',
    'Cash On Hand',
    'cash',
    0,
    1,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37'
  ),
  (
    2,
    'zaad',
    'Zaad Services',
    '',
    1,
    2,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37'
  ),
  (
    3,
    'edahab',
    'E-Dahab',
    '',
    1,
    3,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37'
  ),
  (
    4,
    'bank',
    'Bank',
    '',
    1,
    4,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37'
  ),
  (
    5,
    'trade_in',
    'Trade-in Credit',
    '',
    0,
    5,
    'active',
    '2026-11-21 11:30:37',
    '2026-11-21 11:30:37'
  );

-- --------------------------------------------------------
--
-- Table structure for table `permissions`
--
CREATE TABLE
  `permissions` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `code` varchar(80) NOT NULL,
    `module` varchar(40) NOT NULL,
    `action` varchar(40) NOT NULL,
    `description` varchar(200) DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

--
-- Dumping data for table `permissions`
--
INSERT INTO
  `permissions` (`id`, `code`, `module`, `action`, `description`)
VALUES
  (1, 'dashboard.view', 'dashboard', 'view', NULL),
  (2, 'sales.view', 'sales', 'view', NULL),
  (3, 'sales.create', 'sales', 'create', NULL),
  (4, 'sales.cancel', 'sales', 'cancel', NULL),
  (5, 'sales.approve', 'sales', 'approve', NULL),
  (6, 'sales.print', 'sales', 'print', NULL),
  (7, 'sales.export', 'sales', 'export', NULL),
  (8, 'sales.discount', 'sales', 'discount', NULL),
  (
    9,
    'sales.price_override',
    'sales',
    'price_override',
    NULL
  ),
  (
    10,
    'sales.credit_sale',
    'sales',
    'credit_sale',
    NULL
  ),
  (11, 'sales.view_cost', 'sales', 'view_cost', NULL),
  (12, 'sales.backdate', 'sales', 'backdate', NULL),
  (
    13,
    'sales_returns.view',
    'sales_returns',
    'view',
    NULL
  ),
  (
    14,
    'sales_returns.create',
    'sales_returns',
    'create',
    NULL
  ),
  (
    15,
    'sales_returns.approve',
    'sales_returns',
    'approve',
    NULL
  ),
  (
    16,
    'sales_returns.print',
    'sales_returns',
    'print',
    NULL
  ),
  (
    17,
    'sales_returns.export',
    'sales_returns',
    'export',
    NULL
  ),
  (18, 'quotations.view', 'quotations', 'view', NULL),
  (
    19,
    'quotations.create',
    'quotations',
    'create',
    NULL
  ),
  (20, 'quotations.edit', 'quotations', 'edit', NULL),
  (
    21,
    'quotations.delete',
    'quotations',
    'delete',
    NULL
  ),
  (
    22,
    'quotations.cancel',
    'quotations',
    'cancel',
    NULL
  ),
  (
    23,
    'quotations.convert',
    'quotations',
    'convert',
    NULL
  ),
  (
    24,
    'quotations.print',
    'quotations',
    'print',
    NULL
  ),
  (
    25,
    'quotations.export',
    'quotations',
    'export',
    NULL
  ),
  (26, 'customers.view', 'customers', 'view', NULL),
  (
    27,
    'customers.create',
    'customers',
    'create',
    NULL
  ),
  (28, 'customers.edit', 'customers', 'edit', NULL),
  (
    29,
    'customers.delete',
    'customers',
    'delete',
    NULL
  ),
  (30, 'customers.merge', 'customers', 'merge', NULL),
  (
    31,
    'customers.set_credit_limit',
    'customers',
    'set_credit_limit',
    NULL
  ),
  (
    32,
    'customers.export',
    'customers',
    'export',
    NULL
  ),
  (
    33,
    'customer_payments.view',
    'customer_payments',
    'view',
    NULL
  ),
  (
    34,
    'customer_payments.create',
    'customer_payments',
    'create',
    NULL
  ),
  (
    35,
    'customer_payments.cancel',
    'customer_payments',
    'cancel',
    NULL
  ),
  (
    36,
    'customer_payments.approve',
    'customer_payments',
    'approve',
    NULL
  ),
  (
    37,
    'customer_payments.print',
    'customer_payments',
    'print',
    NULL
  ),
  (
    38,
    'customer_payments.export',
    'customer_payments',
    'export',
    NULL
  ),
  (39, 'purchases.view', 'purchases', 'view', NULL),
  (
    40,
    'purchases.create',
    'purchases',
    'create',
    NULL
  ),
  (41, 'purchases.edit', 'purchases', 'edit', NULL),
  (
    42,
    'purchases.cancel',
    'purchases',
    'cancel',
    NULL
  ),
  (
    43,
    'purchases.approve',
    'purchases',
    'approve',
    NULL
  ),
  (44, 'purchases.print', 'purchases', 'print', NULL),
  (
    45,
    'purchases.export',
    'purchases',
    'export',
    NULL
  ),
  (
    46,
    'purchases.view_cost',
    'purchases',
    'view_cost',
    NULL
  ),
  (
    47,
    'purchase_returns.view',
    'purchase_returns',
    'view',
    NULL
  ),
  (
    48,
    'purchase_returns.create',
    'purchase_returns',
    'create',
    NULL
  ),
  (
    49,
    'purchase_returns.approve',
    'purchase_returns',
    'approve',
    NULL
  ),
  (
    50,
    'purchase_returns.print',
    'purchase_returns',
    'print',
    NULL
  ),
  (
    51,
    'purchase_returns.export',
    'purchase_returns',
    'export',
    NULL
  ),
  (52, 'suppliers.view', 'suppliers', 'view', NULL),
  (
    53,
    'suppliers.create',
    'suppliers',
    'create',
    NULL
  ),
  (54, 'suppliers.edit', 'suppliers', 'edit', NULL),
  (
    55,
    'suppliers.delete',
    'suppliers',
    'delete',
    NULL
  ),
  (56, 'suppliers.merge', 'suppliers', 'merge', NULL),
  (
    57,
    'suppliers.export',
    'suppliers',
    'export',
    NULL
  ),
  (
    58,
    'supplier_payments.view',
    'supplier_payments',
    'view',
    NULL
  ),
  (
    59,
    'supplier_payments.create',
    'supplier_payments',
    'create',
    NULL
  ),
  (
    60,
    'supplier_payments.cancel',
    'supplier_payments',
    'cancel',
    NULL
  ),
  (
    61,
    'supplier_payments.approve',
    'supplier_payments',
    'approve',
    NULL
  ),
  (
    62,
    'supplier_payments.print',
    'supplier_payments',
    'print',
    NULL
  ),
  (
    63,
    'supplier_payments.export',
    'supplier_payments',
    'export',
    NULL
  ),
  (64, 'products.view', 'products', 'view', NULL),
  (65, 'products.create', 'products', 'create', NULL),
  (66, 'products.edit', 'products', 'edit', NULL),
  (67, 'products.delete', 'products', 'delete', NULL),
  (68, 'products.import', 'products', 'import', NULL),
  (69, 'products.export', 'products', 'export', NULL),
  (
    70,
    'products.edit_price',
    'products',
    'edit_price',
    NULL
  ),
  (
    71,
    'products.view_cost',
    'products',
    'view_cost',
    NULL
  ),
  (72, 'inventory.view', 'inventory', 'view', NULL),
  (
    73,
    'inventory.adjust',
    'inventory',
    'adjust',
    NULL
  ),
  (
    74,
    'inventory.approve',
    'inventory',
    'approve',
    NULL
  ),
  (75, 'inventory.count', 'inventory', 'count', NULL),
  (
    76,
    'inventory.export',
    'inventory',
    'export',
    NULL
  ),
  (
    77,
    'stock_transfers.view',
    'stock_transfers',
    'view',
    NULL
  ),
  (
    78,
    'stock_transfers.create',
    'stock_transfers',
    'create',
    NULL
  ),
  (
    79,
    'stock_transfers.dispatch',
    'stock_transfers',
    'dispatch',
    NULL
  ),
  (
    80,
    'stock_transfers.receive',
    'stock_transfers',
    'receive',
    NULL
  ),
  (
    81,
    'stock_transfers.cancel',
    'stock_transfers',
    'cancel',
    NULL
  ),
  (
    82,
    'stock_transfers.approve',
    'stock_transfers',
    'approve',
    NULL
  ),
  (
    83,
    'stock_transfers.print',
    'stock_transfers',
    'print',
    NULL
  ),
  (
    84,
    'device_intakes.view',
    'device_intakes',
    'view',
    NULL
  ),
  (
    85,
    'device_intakes.create',
    'device_intakes',
    'create',
    NULL
  ),
  (
    86,
    'device_intakes.edit',
    'device_intakes',
    'edit',
    NULL
  ),
  (
    87,
    'device_intakes.cancel',
    'device_intakes',
    'cancel',
    NULL
  ),
  (
    88,
    'device_intakes.export',
    'device_intakes',
    'export',
    NULL
  ),
  (89, 'exchanges.view', 'exchanges', 'view', NULL),
  (
    90,
    'exchanges.create',
    'exchanges',
    'create',
    NULL
  ),
  (
    91,
    'exchanges.cancel',
    'exchanges',
    'cancel',
    NULL
  ),
  (92, 'exchanges.print', 'exchanges', 'print', NULL),
  (
    93,
    'exchanges.export',
    'exchanges',
    'export',
    NULL
  ),
  (94, 'repairs.view', 'repairs', 'view', NULL),
  (95, 'repairs.create', 'repairs', 'create', NULL),
  (96, 'repairs.edit', 'repairs', 'edit', NULL),
  (97, 'repairs.assign', 'repairs', 'assign', NULL),
  (
    98,
    'repairs.update_status',
    'repairs',
    'update_status',
    NULL
  ),
  (99, 'repairs.deliver', 'repairs', 'deliver', NULL),
  (100, 'repairs.cancel', 'repairs', 'cancel', NULL),
  (101, 'repairs.print', 'repairs', 'print', NULL),
  (102, 'repairs.export', 'repairs', 'export', NULL),
  (
    103,
    'repairs.view_passcode',
    'repairs',
    'view_passcode',
    NULL
  ),
  (
    104,
    'technicians.view',
    'technicians',
    'view',
    NULL
  ),
  (
    105,
    'technicians.create',
    'technicians',
    'create',
    NULL
  ),
  (
    106,
    'technicians.edit',
    'technicians',
    'edit',
    NULL
  ),
  (
    107,
    'technicians.delete',
    'technicians',
    'delete',
    NULL
  ),
  (
    108,
    'technicians.payout',
    'technicians',
    'payout',
    NULL
  ),
  (109, 'expenses.view', 'expenses', 'view', NULL),
  (
    110,
    'expenses.create',
    'expenses',
    'create',
    NULL
  ),
  (111, 'expenses.edit', 'expenses', 'edit', NULL),
  (
    112,
    'expenses.delete',
    'expenses',
    'delete',
    NULL
  ),
  (
    113,
    'expenses.approve',
    'expenses',
    'approve',
    NULL
  ),
  (
    114,
    'expenses.export',
    'expenses',
    'export',
    NULL
  ),
  (115, 'banking.view', 'banking', 'view', NULL),
  (116, 'banking.create', 'banking', 'create', NULL),
  (117, 'banking.edit', 'banking', 'edit', NULL),
  (118, 'banking.cancel', 'banking', 'cancel', NULL),
  (
    119,
    'banking.approve',
    'banking',
    'approve',
    NULL
  ),
  (120, 'banking.export', 'banking', 'export', NULL),
  (121, 'banking.print', 'banking', 'print', NULL),
  (
    122,
    'day_closing.view',
    'day_closing',
    'view',
    NULL
  ),
  (
    123,
    'day_closing.close',
    'day_closing',
    'close',
    NULL
  ),
  (
    124,
    'day_closing.reopen',
    'day_closing',
    'reopen',
    NULL
  ),
  (125, 'reports.sales', 'reports', 'sales', NULL),
  (126, 'reports.profit', 'reports', 'profit', NULL),
  (
    127,
    'reports.inventory',
    'reports',
    'inventory',
    NULL
  ),
  (
    128,
    'reports.financial',
    'reports',
    'financial',
    NULL
  ),
  (
    129,
    'reports.consolidated',
    'reports',
    'consolidated',
    NULL
  ),
  (130, 'reports.export', 'reports', 'export', NULL),
  (131, 'users.view', 'users', 'view', NULL),
  (132, 'users.create', 'users', 'create', NULL),
  (133, 'users.edit', 'users', 'edit', NULL),
  (134, 'users.delete', 'users', 'delete', NULL),
  (
    135,
    'users.reset_password',
    'users',
    'reset_password',
    NULL
  ),
  (
    136,
    'users.assign_roles',
    'users',
    'assign_roles',
    NULL
  ),
  (137, 'roles.view', 'roles', 'view', NULL),
  (138, 'roles.create', 'roles', 'create', NULL),
  (139, 'roles.edit', 'roles', 'edit', NULL),
  (140, 'roles.delete', 'roles', 'delete', NULL),
  (141, 'branches.view', 'branches', 'view', NULL),
  (
    142,
    'branches.create',
    'branches',
    'create',
    NULL
  ),
  (143, 'branches.edit', 'branches', 'edit', NULL),
  (
    144,
    'branches.access_all',
    'branches',
    'access_all',
    NULL
  ),
  (145, 'settings.view', 'settings', 'view', NULL),
  (146, 'settings.edit', 'settings', 'edit', NULL),
  (147, 'audit.view', 'audit', 'view', NULL),
  (148, 'audit.export', 'audit', 'export', NULL);

-- --------------------------------------------------------
--
-- Table structure for table `products`
--
CREATE TABLE
  `products` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `sku` varchar(40) NOT NULL,
    `barcode` varchar(60) DEFAULT NULL,
    `name` varchar(200) NOT NULL,
    `category_id` bigint (20) UNSIGNED NOT NULL,
    `brand_id` bigint (20) UNSIGNED DEFAULT NULL,
    `unit_id` bigint (20) UNSIGNED NOT NULL,
    `item_condition` enum ('new', 'used', 'trade_in') NOT NULL DEFAULT 'new',
    `product_kind` enum ('stock', 'service') NOT NULL DEFAULT 'stock',
    `is_serialized` tinyint (1) NOT NULL DEFAULT 0,
    `is_spare_part` tinyint (1) NOT NULL DEFAULT 0,
    `ram` varchar(20) DEFAULT NULL,
    `storage` varchar(20) DEFAULT NULL,
    `description` text DEFAULT NULL,
    `image_path` varchar(255) DEFAULT NULL,
    `retail_price` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `wholesale_price` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `last_cost` decimal(14, 4) NOT NULL DEFAULT 0.0000,
    `warranty_months` tinyint (3) UNSIGNED NOT NULL DEFAULT 0,
    `default_supplier_id` bigint (20) UNSIGNED DEFAULT NULL,
    `status` enum ('active', 'inactive', 'archived') NOT NULL DEFAULT 'active',
    `legacy_ref` varchar(40) DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `product_price_history`
--
CREATE TABLE
  `product_price_history` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `product_id` bigint (20) UNSIGNED NOT NULL,
    `branch_id` bigint (20) UNSIGNED DEFAULT NULL,
    `price_type` enum ('retail', 'wholesale', 'cost') NOT NULL DEFAULT 'retail',
    `old_value` decimal(14, 4) DEFAULT NULL,
    `new_value` decimal(14, 4) NOT NULL DEFAULT 0.0000,
    `reason` varchar(150) DEFAULT NULL,
    `changed_by` bigint (20) UNSIGNED NOT NULL,
    `changed_at` datetime NOT NULL DEFAULT current_timestamp()
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `purchases`
--
CREATE TABLE
  `purchases` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `purchase_no` varchar(30) NOT NULL,
    `branch_id` bigint (20) UNSIGNED NOT NULL,
    `warehouse_id` bigint (20) UNSIGNED NOT NULL,
    `supplier_id` bigint (20) UNSIGNED NOT NULL,
    `supplier_invoice_no` varchar(60) DEFAULT NULL,
    `purchase_date` date NOT NULL,
    `due_date` date DEFAULT NULL,
    `subtotal` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `discount_amount` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `additional_cost` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `net_total` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `paid_amount` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `balance_amount` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `payment_status` enum ('unpaid', 'partial', 'paid') NOT NULL DEFAULT 'unpaid',
    `liability_term` enum ('short_term', 'long_term') NOT NULL DEFAULT 'short_term',
    `status` enum ('draft', 'received', 'cancelled') NOT NULL DEFAULT 'draft',
    `notes` varchar(500) DEFAULT NULL,
    `cancelled_by` bigint (20) UNSIGNED DEFAULT NULL,
    `cancelled_at` datetime DEFAULT NULL,
    `cancel_reason` varchar(255) DEFAULT NULL,
    `journal_entry_id` bigint (20) UNSIGNED DEFAULT NULL,
    `legacy_ref` varchar(40) DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL,
    `request_uuid` char(36) DEFAULT NULL
  );

-- --------------------------------------------------------
--
-- Table structure for table `purchase_items`
--
CREATE TABLE
  `purchase_items` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `purchase_id` bigint (20) UNSIGNED NOT NULL,
    `line_no` smallint (5) UNSIGNED NOT NULL,
    `product_id` bigint (20) UNSIGNED NOT NULL,
    `qty` decimal(14, 3) NOT NULL DEFAULT 0.000,
    `unit_cost` decimal(14, 4) NOT NULL DEFAULT 0.0000,
    `additional_cost_per_unit` decimal(14, 4) NOT NULL DEFAULT 0.0000,
    `line_total` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `new_retail_price` decimal(14, 2) DEFAULT NULL,
    `new_wholesale_price` decimal(14, 2) DEFAULT NULL,
    `returned_qty` decimal(14, 3) NOT NULL DEFAULT 0.000,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
  );

-- --------------------------------------------------------
--
-- Table structure for table `purchase_returns`
--
CREATE TABLE
  `purchase_returns` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `return_no` varchar(30) NOT NULL,
    `branch_id` bigint (20) UNSIGNED NOT NULL,
    `warehouse_id` bigint (20) UNSIGNED NOT NULL,
    `supplier_id` bigint (20) UNSIGNED NOT NULL,
    `purchase_id` bigint (20) UNSIGNED DEFAULT NULL,
    `return_date` date NOT NULL,
    `settlement` enum ('cash_refund', 'supplier_credit') NOT NULL DEFAULT 'cash_refund',
    `total_amount` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `refund_received` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `reason` varchar(255) NOT NULL,
    `status` enum (
      'pending_approval',
      'completed',
      'rejected',
      'cancelled'
    ) NOT NULL DEFAULT 'pending_approval',
    `approved_by` bigint (20) UNSIGNED DEFAULT NULL,
    `approved_at` datetime DEFAULT NULL,
    `journal_entry_id` bigint (20) UNSIGNED DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL,
    `request_uuid` char(36) DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `purchase_return_items`
--
CREATE TABLE
  `purchase_return_items` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `return_id` bigint (20) UNSIGNED NOT NULL,
    `purchase_item_id` bigint (20) UNSIGNED DEFAULT NULL,
    `product_id` bigint (20) UNSIGNED NOT NULL,
    `inventory_unit_id` bigint (20) UNSIGNED DEFAULT NULL,
    `qty` decimal(14, 3) NOT NULL DEFAULT 0.000,
    `unit_cost` decimal(14, 4) NOT NULL DEFAULT 0.0000,
    `line_total` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `quotations`
--
CREATE TABLE
  `quotations` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `quotation_no` varchar(30) NOT NULL,
    `branch_id` bigint (20) UNSIGNED NOT NULL,
    `customer_id` bigint (20) UNSIGNED NOT NULL,
    `contact_name` varchar(150) DEFAULT NULL,
    `contact_phone` varchar(30) DEFAULT NULL,
    `quotation_date` date NOT NULL,
    `valid_until` date NOT NULL,
    `price_level` enum ('retail', 'wholesale') NOT NULL DEFAULT 'retail',
    `subtotal` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `discount_amount` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `net_total` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `terms` text DEFAULT NULL,
    `status` enum (
      'draft',
      'sent',
      'accepted',
      'rejected',
      'expired',
      'converted',
      'cancelled'
    ) NOT NULL DEFAULT 'draft',
    `converted_sale_id` bigint (20) UNSIGNED DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL
  );

-- --------------------------------------------------------
--
-- Table structure for table `quotation_items`
--
CREATE TABLE
  `quotation_items` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `quotation_id` bigint (20) UNSIGNED NOT NULL,
    `line_no` smallint (5) UNSIGNED NOT NULL,
    `product_id` bigint (20) UNSIGNED NOT NULL,
    `qty` decimal(14, 3) NOT NULL DEFAULT 0.000,
    `unit_price` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `line_total` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `repair_jobs`
--
CREATE TABLE
  `repair_jobs` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `job_no` varchar(30) NOT NULL,
    `branch_id` bigint (20) UNSIGNED NOT NULL,
    `job_type` enum ('customer_repair', 'used_refurbishment') NOT NULL DEFAULT 'customer_repair',
    `customer_id` bigint (20) UNSIGNED NOT NULL,
    `technician_id` bigint (20) UNSIGNED DEFAULT NULL,
    `device_intake_id` bigint (20) UNSIGNED DEFAULT NULL,
    `device_name` varchar(150) NOT NULL,
    `brand` varchar(60) DEFAULT NULL,
    `serial_imei` varchar(40) DEFAULT NULL,
    `passcode_enc` varbinary(255) DEFAULT NULL,
    `reported_problem` text NOT NULL,
    `diagnostic_notes` text DEFAULT NULL,
    `status` enum (
      'received',
      'in_progress',
      'ready_for_pickup',
      'delivered',
      'cancelled'
    ) NOT NULL DEFAULT 'received',
    `intake_date` date NOT NULL,
    `expected_completion_date` date DEFAULT NULL,
    `completed_at` datetime DEFAULT NULL,
    `delivered_at` datetime DEFAULT NULL,
    `repair_service_id` bigint (20) UNSIGNED DEFAULT NULL,
    `service_description` varchar(200) DEFAULT NULL,
    `service_price` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `technician_cost` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `discount_amount` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `sale_id` bigint (20) UNSIGNED DEFAULT NULL,
    `cancel_reason` varchar(255) DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL,
    `request_uuid` char(36) DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `repair_job_parts`
--
CREATE TABLE
  `repair_job_parts` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `repair_job_id` bigint (20) UNSIGNED NOT NULL,
    `warehouse_id` bigint (20) UNSIGNED NOT NULL,
    `product_id` bigint (20) UNSIGNED NOT NULL,
    `inventory_unit_id` bigint (20) UNSIGNED DEFAULT NULL,
    `qty` decimal(14, 3) NOT NULL DEFAULT 0.000,
    `unit_price` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `unit_cost` decimal(14, 4) NOT NULL DEFAULT 0.0000,
    `charge_mode` enum ('billed', 'capitalized') NOT NULL DEFAULT 'billed',
    `line_total` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `status` enum ('attached', 'removed') NOT NULL DEFAULT 'attached',
    `removed_at` datetime DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `repair_services`
--
CREATE TABLE
  `repair_services` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `name` varchar(120) NOT NULL,
    `default_labor_price` decimal(14, 2) NOT NULL DEFAULT 0.00,
    `description` varchar(255) DEFAULT NULL,
    `status` enum ('active', 'inactive') NOT NULL DEFAULT 'active',
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- Table structure for table `roles`
--
CREATE TABLE
  `roles` (
    `id` bigint (20) UNSIGNED NOT NULL,
    `code` varchar(40) NOT NULL,
    `name` varchar(80) NOT NULL,
    `description` varchar(255) DEFAULT NULL,
    `is_system` tinyint (1) NOT NULL DEFAULT 0,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` bigint (20) UNSIGNED DEFAULT NULL,
    `updated_by` bigint (20) UNSIGNED DEFAULT NULL
  ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

--
-- Indexes for dumped tables
--
--
-- Indexes for table `approval_requests`
--
ALTER TABLE `approval_requests` ADD PRIMARY KEY (`id`),
ADD KEY `ix_approval_entity` (`entity_type`, `entity_id`),
ADD KEY `ix_approval_queue` (`branch_id`, `status`),
ADD KEY `ix_approval_requests_requested_by` (`requested_by`),
ADD KEY `ix_approval_requests_decided_by` (`decided_by`);

--
-- Indexes for table `audit_logs`
--
ALTER TABLE `audit_logs` ADD PRIMARY KEY (`id`),
ADD KEY `ix_audit_user` (`user_id`, `created_at`),
ADD KEY `ix_audit_entity` (`entity_type`, `entity_id`),
ADD KEY `ix_audit_time` (`created_at`),
ADD KEY `ix_audit_logs_branch_id` (`branch_id`);

--
-- Indexes for table `branches`
--
ALTER TABLE `branches` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_branches_code` (`code`),
ADD KEY `fk_branches_created_by` (`created_by`),
ADD KEY `fk_branches_updated_by` (`updated_by`);

--
-- Indexes for table `branch_products`
--
ALTER TABLE `branch_products` ADD PRIMARY KEY (`branch_id`, `product_id`),
ADD KEY `ix_branch_products_product_id` (`product_id`),
ADD KEY `fk_branch_products_created_by` (`created_by`),
ADD KEY `fk_branch_products_updated_by` (`updated_by`);

--
-- Indexes for table `brands`
--
ALTER TABLE `brands` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_brands_name` (`name`),
ADD KEY `fk_brands_created_by` (`created_by`),
ADD KEY `fk_brands_updated_by` (`updated_by`);

--
-- Indexes for table `categories`
--
ALTER TABLE `categories` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_categories_name` (`name`),
ADD KEY `ix_categories_parent_id` (`parent_id`),
ADD KEY `fk_categories_created_by` (`created_by`),
ADD KEY `fk_categories_updated_by` (`updated_by`);

--
-- Indexes for table `company_settings`
--
ALTER TABLE `company_settings` ADD PRIMARY KEY (`id`),
ADD KEY `ix_company_settings_walk_in_customer_id` (`walk_in_customer_id`),
ADD KEY `fk_company_settings_created_by` (`created_by`),
ADD KEY `fk_company_settings_updated_by` (`updated_by`);

--
-- Indexes for table `customers`
--
ALTER TABLE `customers` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_customers_code` (`code`),
ADD UNIQUE KEY `uq_customers_name_phone` (`name`, `phone_normalized`),
ADD KEY `ix_customers_name` (`name`),
ADD KEY `ix_customers_phone_normalized` (`phone_normalized`),
ADD KEY `ix_customers_home_branch_id` (`home_branch_id`),
ADD KEY `ix_customers_linked_supplier_id` (`linked_supplier_id`),
ADD KEY `fk_customers_created_by` (`created_by`),
ADD KEY `fk_customers_updated_by` (`updated_by`);

--
-- Indexes for table `customer_payments`
--
ALTER TABLE `customer_payments` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_custpay_no` (`branch_id`, `payment_no`),
ADD UNIQUE KEY `uq_customer_payments_request` (`request_uuid`),
ADD KEY `ix_custpay_customer` (`customer_id`, `payment_date`),
ADD KEY `ix_custpay_branch_date` (`branch_id`, `payment_date`),
ADD KEY `ix_customer_payments_sale_id` (`sale_id`),
ADD KEY `ix_customer_payments_repair_job_id` (`repair_job_id`),
ADD KEY `ix_customer_payments_sales_return_id` (`sales_return_id`),
ADD KEY `ix_customer_payments_exchange_id` (`exchange_id`),
ADD KEY `ix_customer_payments_payment_method_id` (`payment_method_id`),
ADD KEY `ix_customer_payments_financial_account_id` (`financial_account_id`),
ADD KEY `ix_customer_payments_voided_by` (`voided_by`),
ADD KEY `ix_customer_payments_journal_entry_id` (`journal_entry_id`),
ADD KEY `fk_customer_payments_created_by` (`created_by`),
ADD KEY `fk_customer_payments_updated_by` (`updated_by`);

--
-- Indexes for table `day_closings`
--
ALTER TABLE `day_closings` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_dayclose` (
  `branch_id`,
  `closing_date`,
  `financial_account_id`
),
ADD KEY `ix_day_closings_financial_account_id` (`financial_account_id`),
ADD KEY `ix_day_closings_closed_by` (`closed_by`);

--
-- Indexes for table `device_intakes`
--
ALTER TABLE `device_intakes` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_intake_no` (`branch_id`, `intake_no`),
ADD UNIQUE KEY `uq_device_intakes_request` (`request_uuid`),
ADD KEY `ix_intake_customer` (`customer_id`),
ADD KEY `ix_device_intakes_warehouse_id` (`warehouse_id`),
ADD KEY `ix_device_intakes_product_id` (`product_id`),
ADD KEY `ix_device_intakes_inventory_unit_id` (`inventory_unit_id`),
ADD KEY `ix_device_intakes_payment_method_id` (`payment_method_id`),
ADD KEY `ix_device_intakes_financial_account_id` (`financial_account_id`),
ADD KEY `ix_device_intakes_journal_entry_id` (`journal_entry_id`),
ADD KEY `fk_device_intakes_created_by` (`created_by`),
ADD KEY `fk_device_intakes_updated_by` (`updated_by`),
ADD KEY `fk_intake_wh_branch` (`warehouse_id`, `branch_id`);

--
-- Indexes for table `document_sequences`
--
ALTER TABLE `document_sequences` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_docseq` (`branch_id`, `doc_type`, `period_key`);

--
-- Indexes for table `exchanges`
--
ALTER TABLE `exchanges` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_exchanges_intake_id` (`intake_id`),
ADD UNIQUE KEY `uq_exchanges_sale_id` (`sale_id`),
ADD UNIQUE KEY `uq_exchange_no` (`branch_id`, `exchange_no`),
ADD KEY `ix_exchanges_customer_id` (`customer_id`),
ADD KEY `ix_exchanges_journal_entry_id` (`journal_entry_id`),
ADD KEY `ix_exchanges_reversal_journal_entry_id` (`reversal_journal_entry_id`),
ADD KEY `ix_exchanges_cancelled_by` (`cancelled_by`),
ADD KEY `fk_exchanges_created_by` (`created_by`),
ADD KEY `fk_exchanges_updated_by` (`updated_by`);

--
-- Indexes for table `expenses`
--
ALTER TABLE `expenses` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_expenses_no` (`branch_id`, `expense_no`),
ADD UNIQUE KEY `uq_expenses_request` (`request_uuid`),
ADD KEY `ix_expenses_branch_date` (`branch_id`, `expense_date`),
ADD KEY `ix_expenses_cat` (`expense_category_id`, `expense_date`),
ADD KEY `ix_expenses_payment_method_id` (`payment_method_id`),
ADD KEY `ix_expenses_financial_account_id` (`financial_account_id`),
ADD KEY `ix_expenses_approved_by` (`approved_by`),
ADD KEY `ix_expenses_voided_by` (`voided_by`),
ADD KEY `ix_expenses_journal_entry_id` (`journal_entry_id`),
ADD KEY `fk_expenses_created_by` (`created_by`),
ADD KEY `fk_expenses_updated_by` (`updated_by`);

--
-- Indexes for table `expense_categories`
--
ALTER TABLE `expense_categories` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_expense_categories_name` (`name`),
ADD KEY `ix_expense_categories_gl_account_id` (`gl_account_id`),
ADD KEY `fk_expense_categories_created_by` (`created_by`),
ADD KEY `fk_expense_categories_updated_by` (`updated_by`);

--
-- Indexes for table `financial_accounts`
--
ALTER TABLE `financial_accounts` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_finacc_bank_no` (`bank_name`, `account_no`),
ADD KEY `ix_finacc_branch_type` (`branch_id`, `account_type`),
ADD KEY `ix_financial_accounts_payment_method_id` (`payment_method_id`),
ADD KEY `ix_financial_accounts_gl_account_id` (`gl_account_id`),
ADD KEY `fk_financial_accounts_created_by` (`created_by`),
ADD KEY `fk_financial_accounts_updated_by` (`updated_by`);

--
-- Indexes for table `fund_transfers`
--
ALTER TABLE `fund_transfers` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_fundtr_no` (`branch_id`, `transfer_no`),
ADD UNIQUE KEY `uq_fund_transfers_request` (`request_uuid`),
ADD KEY `ix_fund_transfers_from_account_id` (`from_account_id`),
ADD KEY `ix_fund_transfers_to_account_id` (`to_account_id`),
ADD KEY `ix_fund_transfers_handled_by_user_id` (`handled_by_user_id`),
ADD KEY `ix_fund_transfers_voided_by` (`voided_by`),
ADD KEY `ix_fund_transfers_journal_entry_id` (`journal_entry_id`),
ADD KEY `fk_fund_transfers_created_by` (`created_by`),
ADD KEY `fk_fund_transfers_updated_by` (`updated_by`);

--
-- Indexes for table `gl_accounts`
--
ALTER TABLE `gl_accounts` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_gl_accounts_code` (`code`),
ADD KEY `ix_gl_accounts_parent_id` (`parent_id`),
ADD KEY `fk_gl_accounts_created_by` (`created_by`),
ADD KEY `fk_gl_accounts_updated_by` (`updated_by`);

--
-- Indexes for table `import_batches`
--
ALTER TABLE `import_batches` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_import_hash` (`import_type`, `file_hash`),
ADD KEY `ix_import_batches_branch_id` (`branch_id`),
ADD KEY `fk_import_batches_created_by` (`created_by`),
ADD KEY `fk_import_batches_updated_by` (`updated_by`);

--
-- Indexes for table `inventory_units`
--
ALTER TABLE `inventory_units` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_inventory_units_serial_no` (`serial_no`),
ADD KEY `ix_units_prod` (`product_id`, `status`),
ADD KEY `ix_units_wh` (`warehouse_id`, `status`),
ADD KEY `ix_inventory_units_branch_id` (`branch_id`),
ADD KEY `fk_inventory_units_created_by` (`created_by`),
ADD KEY `fk_inventory_units_updated_by` (`updated_by`);

--
-- Indexes for table `journal_entries`
--
ALTER TABLE `journal_entries` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_journal_entries_entry_no` (`entry_no`),
ADD KEY `ix_je_source` (`source_type`, `source_id`),
ADD KEY `ix_je_branch_date` (`branch_id`, `entry_date`),
ADD KEY `ix_journal_entries_reversal_of_id` (`reversal_of_id`),
ADD KEY `fk_journal_entries_created_by` (`created_by`);

--
-- Indexes for table `journal_lines`
--
ALTER TABLE `journal_lines` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_jl_line` (`journal_entry_id`, `line_no`),
ADD KEY `ix_jl_gl` (`gl_account_id`, `branch_id`),
ADD KEY `ix_jl_customer` (`customer_id`),
ADD KEY `ix_jl_supplier` (`supplier_id`),
ADD KEY `ix_jl_finacc` (`financial_account_id`),
ADD KEY `ix_journal_lines_branch_id` (`branch_id`),
ADD KEY `ix_journal_lines_technician_id` (`technician_id`);

--
-- Indexes for table `payment_allocations`
--
ALTER TABLE `payment_allocations` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_payalloc` (`payment_id`, `sale_id`),
ADD KEY `ix_payalloc_sale` (`sale_id`);

--
-- Indexes for table `payment_methods`
--
ALTER TABLE `payment_methods` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_payment_methods_code` (`code`);

--
-- Indexes for table `permissions`
--
ALTER TABLE `permissions` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_permissions_code` (`code`),
ADD KEY `ix_permissions_module` (`module`);

--
-- Indexes for table `products`
--
ALTER TABLE `products` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_products_sku` (`sku`),
ADD UNIQUE KEY `uq_products_barcode` (`barcode`),
ADD KEY `ix_products_name` (`name`),
ADD KEY `ix_products_cat` (`category_id`, `status`),
ADD KEY `ix_products_cond` (`item_condition`, `status`),
ADD KEY `ix_products_brand_id` (`brand_id`),
ADD KEY `ix_products_unit_id` (`unit_id`),
ADD KEY `ix_products_default_supplier_id` (`default_supplier_id`),
ADD KEY `fk_products_created_by` (`created_by`),
ADD KEY `fk_products_updated_by` (`updated_by`);

--
-- Indexes for table `product_price_history`
--
ALTER TABLE `product_price_history` ADD PRIMARY KEY (`id`),
ADD KEY `ix_pph_product` (`product_id`, `changed_at`),
ADD KEY `ix_product_price_history_branch_id` (`branch_id`),
ADD KEY `ix_product_price_history_changed_by` (`changed_by`);

--
-- Indexes for table `purchases`
--
ALTER TABLE `purchases` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_purchases_no` (`branch_id`, `purchase_no`),
ADD UNIQUE KEY `uq_purchases_request` (`request_uuid`),
ADD KEY `ix_purchases_branch_date` (`branch_id`, `purchase_date`),
ADD KEY `ix_purchases_supplier` (`supplier_id`, `purchase_date`),
ADD KEY `ix_purchases_warehouse_id` (`warehouse_id`),
ADD KEY `ix_purchases_cancelled_by` (`cancelled_by`),
ADD KEY `ix_purchases_journal_entry_id` (`journal_entry_id`),
ADD KEY `fk_purchases_created_by` (`created_by`),
ADD KEY `fk_purchases_updated_by` (`updated_by`),
ADD KEY `fk_purchases_wh_branch` (`warehouse_id`, `branch_id`);

--
-- Indexes for table `purchase_items`
--
ALTER TABLE `purchase_items` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_pitems_line` (`purchase_id`, `line_no`),
ADD KEY `ix_pitems_product` (`product_id`);

--
-- Indexes for table `purchase_returns`
--
ALTER TABLE `purchase_returns` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_purret_no` (`branch_id`, `return_no`),
ADD UNIQUE KEY `uq_purchase_returns_request` (`request_uuid`),
ADD KEY `ix_purchase_returns_warehouse_id` (`warehouse_id`),
ADD KEY `ix_purchase_returns_supplier_id` (`supplier_id`),
ADD KEY `ix_purchase_returns_purchase_id` (`purchase_id`),
ADD KEY `ix_purchase_returns_approved_by` (`approved_by`),
ADD KEY `ix_purchase_returns_journal_entry_id` (`journal_entry_id`),
ADD KEY `fk_purchase_returns_created_by` (`created_by`),
ADD KEY `fk_purchase_returns_updated_by` (`updated_by`),
ADD KEY `fk_purret_wh_branch` (`warehouse_id`, `branch_id`);

--
-- Indexes for table `purchase_return_items`
--
ALTER TABLE `purchase_return_items` ADD PRIMARY KEY (`id`),
ADD KEY `ix_purchase_return_items_return_id` (`return_id`),
ADD KEY `ix_purchase_return_items_purchase_item_id` (`purchase_item_id`),
ADD KEY `ix_purchase_return_items_product_id` (`product_id`),
ADD KEY `ix_purchase_return_items_inventory_unit_id` (`inventory_unit_id`);

--
-- Indexes for table `quotations`
--
ALTER TABLE `quotations` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_quo_no` (`branch_id`, `quotation_no`),
ADD KEY `ix_quo_customer` (`customer_id`),
ADD KEY `ix_quotations_converted_sale_id` (`converted_sale_id`),
ADD KEY `fk_quotations_created_by` (`created_by`),
ADD KEY `fk_quotations_updated_by` (`updated_by`);

--
-- Indexes for table `quotation_items`
--
ALTER TABLE `quotation_items` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_quoitems_line` (`quotation_id`, `line_no`),
ADD KEY `ix_quotation_items_product_id` (`product_id`);

--
-- Indexes for table `repair_jobs`
--
ALTER TABLE `repair_jobs` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_repair_no` (`branch_id`, `job_no`),
ADD UNIQUE KEY `uq_repair_jobs_sale_id` (`sale_id`),
ADD UNIQUE KEY `uq_repair_jobs_request` (`request_uuid`),
ADD KEY `ix_repair_status` (`branch_id`, `status`),
ADD KEY `ix_repair_customer` (`customer_id`),
ADD KEY `ix_repair_jobs_technician_id` (`technician_id`),
ADD KEY `ix_repair_jobs_device_intake_id` (`device_intake_id`),
ADD KEY `ix_repair_jobs_repair_service_id` (`repair_service_id`),
ADD KEY `fk_repair_jobs_created_by` (`created_by`),
ADD KEY `fk_repair_jobs_updated_by` (`updated_by`);

--
-- Indexes for table `repair_job_parts`
--
ALTER TABLE `repair_job_parts` ADD PRIMARY KEY (`id`),
ADD KEY `ix_repair_job_parts_repair_job_id` (`repair_job_id`),
ADD KEY `ix_repair_job_parts_warehouse_id` (`warehouse_id`),
ADD KEY `ix_repair_job_parts_product_id` (`product_id`),
ADD KEY `ix_repair_job_parts_inventory_unit_id` (`inventory_unit_id`);

--
-- Indexes for table `repair_services`
--
ALTER TABLE `repair_services` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_repair_services_name` (`name`),
ADD KEY `fk_repair_services_created_by` (`created_by`),
ADD KEY `fk_repair_services_updated_by` (`updated_by`);

--
-- Indexes for table `roles`
--
ALTER TABLE `roles` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_roles_code` (`code`),
ADD KEY `fk_roles_created_by` (`created_by`),
ADD KEY `fk_roles_updated_by` (`updated_by`);

--
-- Indexes for table `role_limits`
--
ALTER TABLE `role_limits` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_role_limit` (`role_id`, `limit_key`),
ADD KEY `fk_role_limits_created_by` (`created_by`),
ADD KEY `fk_role_limits_updated_by` (`updated_by`);

--
-- Indexes for table `role_permissions`
--
ALTER TABLE `role_permissions` ADD PRIMARY KEY (`role_id`, `permission_id`),
ADD KEY `ix_role_permissions_permission_id` (`permission_id`);

--
-- Indexes for table `sales`
--
ALTER TABLE `sales` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_sales_no` (`branch_id`, `sale_no`),
ADD UNIQUE KEY `uq_sales_request` (`request_uuid`),
ADD KEY `ix_sales_branch_date` (`branch_id`, `sale_date`),
ADD KEY `ix_sales_customer` (`customer_id`, `sale_date`),
ADD KEY `ix_sales_status` (`branch_id`, `status`, `payment_status`),
ADD KEY `ix_sales_warehouse_id` (`warehouse_id`),
ADD KEY `ix_sales_quotation_id` (`quotation_id`),
ADD KEY `ix_sales_repair_job_id` (`repair_job_id`),
ADD KEY `ix_sales_cancelled_by` (`cancelled_by`),
ADD KEY `ix_sales_journal_entry_id` (`journal_entry_id`),
ADD KEY `fk_sales_created_by` (`created_by`),
ADD KEY `fk_sales_updated_by` (`updated_by`),
ADD KEY `fk_sales_wh_branch` (`warehouse_id`, `branch_id`);

--
-- Indexes for table `sales_returns`
--
ALTER TABLE `sales_returns` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_salesret_no` (`branch_id`, `return_no`),
ADD UNIQUE KEY `uq_sales_returns_request` (`request_uuid`),
ADD KEY `ix_salesret_sale` (`sale_id`),
ADD KEY `ix_sales_returns_customer_id` (`customer_id`),
ADD KEY `ix_sales_returns_approved_by` (`approved_by`),
ADD KEY `ix_sales_returns_journal_entry_id` (`journal_entry_id`),
ADD KEY `fk_sales_returns_created_by` (`created_by`),
ADD KEY `fk_sales_returns_updated_by` (`updated_by`);

--
-- Indexes for table `sales_return_items`
--
ALTER TABLE `sales_return_items` ADD PRIMARY KEY (`id`),
ADD KEY `ix_sales_return_items_return_id` (`return_id`),
ADD KEY `ix_sales_return_items_sale_item_id` (`sale_item_id`),
ADD KEY `ix_sales_return_items_product_id` (`product_id`),
ADD KEY `ix_sales_return_items_inventory_unit_id` (`inventory_unit_id`);

--
-- Indexes for table `sale_items`
--
ALTER TABLE `sale_items` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_saleitems_line` (`sale_id`, `line_no`),
ADD KEY `ix_saleitems_product` (`product_id`),
ADD KEY `ix_sale_items_repair_service_id` (`repair_service_id`),
ADD KEY `ix_sale_items_inventory_unit_id` (`inventory_unit_id`);

--
-- Indexes for table `stock_adjustments`
--
ALTER TABLE `stock_adjustments` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_stockadj_no` (`branch_id`, `adjustment_no`),
ADD UNIQUE KEY `uq_stock_adjustments_request` (`request_uuid`),
ADD KEY `ix_stock_adjustments_warehouse_id` (`warehouse_id`),
ADD KEY `ix_stock_adjustments_approved_by` (`approved_by`),
ADD KEY `fk_stock_adjustments_created_by` (`created_by`),
ADD KEY `fk_stock_adjustments_updated_by` (`updated_by`),
ADD KEY `fk_stockadj_wh_branch` (`warehouse_id`, `branch_id`);

--
-- Indexes for table `stock_adjustment_items`
--
ALTER TABLE `stock_adjustment_items` ADD PRIMARY KEY (`id`),
ADD KEY `ix_stock_adjustment_items_adjustment_id` (`adjustment_id`),
ADD KEY `ix_stock_adjustment_items_product_id` (`product_id`),
ADD KEY `ix_stock_adjustment_items_inventory_unit_id` (`inventory_unit_id`);

--
-- Indexes for table `stock_balances`
--
ALTER TABLE `stock_balances` ADD PRIMARY KEY (`warehouse_id`, `product_id`),
ADD KEY `ix_stockbal_branch_prod` (`branch_id`, `product_id`),
ADD KEY `ix_stock_balances_product_id` (`product_id`),
ADD KEY `fk_stock_balances_wh_branch` (`warehouse_id`, `branch_id`);

--
-- Indexes for table `stock_movements`
--
ALTER TABLE `stock_movements` ADD PRIMARY KEY (`id`),
ADD KEY `ix_stockmov_prod` (`product_id`, `warehouse_id`, `id`),
ADD KEY `ix_stockmov_ref` (`ref_type`, `ref_id`),
ADD KEY `ix_stockmov_date` (`branch_id`, `movement_date`),
ADD KEY `ix_stock_movements_warehouse_id` (`warehouse_id`),
ADD KEY `ix_stock_movements_inventory_unit_id` (`inventory_unit_id`),
ADD KEY `fk_stock_movements_created_by` (`created_by`),
ADD KEY `fk_stockmov_wh_branch` (`warehouse_id`, `branch_id`);

--
-- Indexes for table `stock_transfers`
--
ALTER TABLE `stock_transfers` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_transfer_no` (`from_branch_id`, `transfer_no`),
ADD UNIQUE KEY `uq_stock_transfers_request` (`request_uuid`),
ADD KEY `ix_stock_transfers_from_warehouse_id` (`from_warehouse_id`),
ADD KEY `ix_stock_transfers_to_branch_id` (`to_branch_id`),
ADD KEY `ix_stock_transfers_to_warehouse_id` (`to_warehouse_id`),
ADD KEY `ix_stock_transfers_dispatched_by` (`dispatched_by`),
ADD KEY `ix_stock_transfers_received_by` (`received_by`),
ADD KEY `fk_stock_transfers_created_by` (`created_by`),
ADD KEY `fk_stock_transfers_updated_by` (`updated_by`),
ADD KEY `fk_transfer_from_wh` (`from_warehouse_id`, `from_branch_id`),
ADD KEY `fk_transfer_to_wh` (`to_warehouse_id`, `to_branch_id`);

--
-- Indexes for table `stock_transfer_items`
--
ALTER TABLE `stock_transfer_items` ADD PRIMARY KEY (`id`),
ADD KEY `ix_stock_transfer_items_transfer_id` (`transfer_id`),
ADD KEY `ix_stock_transfer_items_product_id` (`product_id`),
ADD KEY `ix_stock_transfer_items_inventory_unit_id` (`inventory_unit_id`);

--
-- Indexes for table `suppliers`
--
ALTER TABLE `suppliers` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_suppliers_code` (`code`),
ADD UNIQUE KEY `uq_suppliers_name_phone` (`name`, `phone_normalized`),
ADD KEY `ix_suppliers_name` (`name`),
ADD KEY `ix_suppliers_phone_normalized` (`phone_normalized`),
ADD KEY `fk_suppliers_created_by` (`created_by`),
ADD KEY `fk_suppliers_updated_by` (`updated_by`);

--
-- Indexes for table `supplier_payments`
--
ALTER TABLE `supplier_payments` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_supay_no` (`branch_id`, `payment_no`),
ADD UNIQUE KEY `uq_supplier_payments_request` (`request_uuid`),
ADD KEY `ix_supay_supplier` (`supplier_id`, `payment_date`),
ADD KEY `ix_supplier_payments_purchase_id` (`purchase_id`),
ADD KEY `ix_supplier_payments_purchase_return_id` (`purchase_return_id`),
ADD KEY `ix_supplier_payments_payment_method_id` (`payment_method_id`),
ADD KEY `ix_supplier_payments_financial_account_id` (`financial_account_id`),
ADD KEY `ix_supplier_payments_voided_by` (`voided_by`),
ADD KEY `ix_supplier_payments_journal_entry_id` (`journal_entry_id`),
ADD KEY `fk_supplier_payments_created_by` (`created_by`),
ADD KEY `fk_supplier_payments_updated_by` (`updated_by`);

--
-- Indexes for table `supplier_payment_allocations`
--
ALTER TABLE `supplier_payment_allocations` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_supayalloc` (`payment_id`, `purchase_id`),
ADD KEY `ix_supplier_payment_allocations_purchase_id` (`purchase_id`);

--
-- Indexes for table `technicians`
--
ALTER TABLE `technicians` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_technicians_user_id` (`user_id`),
ADD KEY `ix_technicians_branch_id` (`branch_id`),
ADD KEY `fk_technicians_created_by` (`created_by`),
ADD KEY `fk_technicians_updated_by` (`updated_by`);

--
-- Indexes for table `technician_ledger`
--
ALTER TABLE `technician_ledger` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_technician_ledger_request` (`request_uuid`),
ADD KEY `ix_techledger` (`technician_id`, `id`),
ADD KEY `ix_technician_ledger_branch_id` (`branch_id`),
ADD KEY `ix_technician_ledger_repair_job_id` (`repair_job_id`),
ADD KEY `ix_technician_ledger_financial_account_id` (`financial_account_id`),
ADD KEY `fk_technician_ledger_created_by` (`created_by`);

--
-- Indexes for table `units`
--
ALTER TABLE `units` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_units_code` (`code`),
ADD KEY `fk_units_created_by` (`created_by`),
ADD KEY `fk_units_updated_by` (`updated_by`);

--
-- Indexes for table `users`
--
ALTER TABLE `users` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_users_username` (`username`),
ADD KEY `ix_users_default_branch_id` (`default_branch_id`),
ADD KEY `fk_users_created_by` (`created_by`),
ADD KEY `fk_users_updated_by` (`updated_by`);

--
-- Indexes for table `user_branch_roles`
--
ALTER TABLE `user_branch_roles` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_ubr` (`user_id`, `branch_key`, `role_id`),
ADD KEY `ix_user_branch_roles_branch_id` (`branch_id`),
ADD KEY `ix_user_branch_roles_role_id` (`role_id`),
ADD KEY `fk_user_branch_roles_created_by` (`created_by`),
ADD KEY `fk_user_branch_roles_updated_by` (`updated_by`);

--
-- Indexes for table `warehouses`
--
ALTER TABLE `warehouses` ADD PRIMARY KEY (`id`),
ADD UNIQUE KEY `uq_warehouses_branch_code` (`branch_id`, `code`),
ADD UNIQUE KEY `uq_warehouses_id_branch` (`id`, `branch_id`),
ADD KEY `fk_warehouses_created_by` (`created_by`),
ADD KEY `fk_warehouses_updated_by` (`updated_by`);

--
-- AUTO_INCREMENT for dumped tables
--
--
-- AUTO_INCREMENT for table `approval_requests`
--
ALTER TABLE `approval_requests` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `audit_logs`
--
ALTER TABLE `audit_logs` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `branches`
--
ALTER TABLE `branches` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT,
AUTO_INCREMENT = 2;

--
-- AUTO_INCREMENT for table `brands`
--
ALTER TABLE `brands` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `categories`
--
ALTER TABLE `categories` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT,
AUTO_INCREMENT = 19;

--
-- AUTO_INCREMENT for table `customers`
--
ALTER TABLE `customers` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT,
AUTO_INCREMENT = 2;

--
-- AUTO_INCREMENT for table `customer_payments`
--
ALTER TABLE `customer_payments` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `day_closings`
--
ALTER TABLE `day_closings` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `device_intakes`
--
ALTER TABLE `device_intakes` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `document_sequences`
--
ALTER TABLE `document_sequences` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `exchanges`
--
ALTER TABLE `exchanges` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `expenses`
--
ALTER TABLE `expenses` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `expense_categories`
--
ALTER TABLE `expense_categories` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT,
AUTO_INCREMENT = 10;

--
-- AUTO_INCREMENT for table `financial_accounts`
--
ALTER TABLE `financial_accounts` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT,
AUTO_INCREMENT = 4;

--
-- AUTO_INCREMENT for table `fund_transfers`
--
ALTER TABLE `fund_transfers` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `gl_accounts`
--
ALTER TABLE `gl_accounts` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT,
AUTO_INCREMENT = 70;

--
-- AUTO_INCREMENT for table `import_batches`
--
ALTER TABLE `import_batches` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `inventory_units`
--
ALTER TABLE `inventory_units` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `journal_entries`
--
ALTER TABLE `journal_entries` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `journal_lines`
--
ALTER TABLE `journal_lines` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `payment_allocations`
--
ALTER TABLE `payment_allocations` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `payment_methods`
--
ALTER TABLE `payment_methods` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT,
AUTO_INCREMENT = 6;

--
-- AUTO_INCREMENT for table `permissions`
--
ALTER TABLE `permissions` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT,
AUTO_INCREMENT = 149;

--
-- AUTO_INCREMENT for table `products`
--
ALTER TABLE `products` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `product_price_history`
--
ALTER TABLE `product_price_history` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `purchases`
--
ALTER TABLE `purchases` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `purchase_items`
--
ALTER TABLE `purchase_items` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `purchase_returns`
--
ALTER TABLE `purchase_returns` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `purchase_return_items`
--
ALTER TABLE `purchase_return_items` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `quotations`
--
ALTER TABLE `quotations` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `quotation_items`
--
ALTER TABLE `quotation_items` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `repair_jobs`
--
ALTER TABLE `repair_jobs` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `repair_job_parts`
--
ALTER TABLE `repair_job_parts` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `repair_services`
--
ALTER TABLE `repair_services` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `roles`
--
ALTER TABLE `roles` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT,
AUTO_INCREMENT = 8;

--
-- AUTO_INCREMENT for table `role_limits`
--
ALTER TABLE `role_limits` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT,
AUTO_INCREMENT = 12;

--
-- AUTO_INCREMENT for table `sales`
--
ALTER TABLE `sales` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `sales_returns`
--
ALTER TABLE `sales_returns` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `sales_return_items`
--
ALTER TABLE `sales_return_items` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `sale_items`
--
ALTER TABLE `sale_items` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `stock_adjustments`
--
ALTER TABLE `stock_adjustments` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `stock_adjustment_items`
--
ALTER TABLE `stock_adjustment_items` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `stock_movements`
--
ALTER TABLE `stock_movements` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `stock_transfers`
--
ALTER TABLE `stock_transfers` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `stock_transfer_items`
--
ALTER TABLE `stock_transfer_items` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `suppliers`
--
ALTER TABLE `suppliers` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `supplier_payments`
--
ALTER TABLE `supplier_payments` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `supplier_payment_allocations`
--
ALTER TABLE `supplier_payment_allocations` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `technicians`
--
ALTER TABLE `technicians` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `technician_ledger`
--
ALTER TABLE `technician_ledger` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `units`
--
ALTER TABLE `units` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT,
AUTO_INCREMENT = 2;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `user_branch_roles`
--
ALTER TABLE `user_branch_roles` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `warehouses`
--
ALTER TABLE `warehouses` MODIFY `id` bigint (20) UNSIGNED NOT NULL AUTO_INCREMENT,
AUTO_INCREMENT = 2;

--
-- Constraints for dumped tables
--
--
-- Constraints for table `approval_requests`
--
ALTER TABLE `approval_requests` ADD CONSTRAINT `fk_approval_requests_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_approval_requests_decided_by` FOREIGN KEY (`decided_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_approval_requests_requested_by` FOREIGN KEY (`requested_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `audit_logs`
--
ALTER TABLE `audit_logs` ADD CONSTRAINT `fk_audit_logs_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_audit_logs_user_id` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);

--
-- Constraints for table `branches`
--
ALTER TABLE `branches` ADD CONSTRAINT `fk_branches_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_branches_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `branch_products`
--
ALTER TABLE `branch_products` ADD CONSTRAINT `fk_branch_products_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_branch_products_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_branch_products_product_id` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
ADD CONSTRAINT `fk_branch_products_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `brands`
--
ALTER TABLE `brands` ADD CONSTRAINT `fk_brands_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_brands_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `categories`
--
ALTER TABLE `categories` ADD CONSTRAINT `fk_categories_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_categories_parent_id` FOREIGN KEY (`parent_id`) REFERENCES `categories` (`id`),
ADD CONSTRAINT `fk_categories_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `company_settings`
--
ALTER TABLE `company_settings` ADD CONSTRAINT `fk_company_settings_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_company_settings_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_company_settings_walk_in_customer_id` FOREIGN KEY (`walk_in_customer_id`) REFERENCES `customers` (`id`);

--
-- Constraints for table `customers`
--
ALTER TABLE `customers` ADD CONSTRAINT `fk_customers_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_customers_home_branch_id` FOREIGN KEY (`home_branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_customers_linked_supplier_id` FOREIGN KEY (`linked_supplier_id`) REFERENCES `suppliers` (`id`),
ADD CONSTRAINT `fk_customers_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `customer_payments`
--
ALTER TABLE `customer_payments` ADD CONSTRAINT `fk_customer_payments_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_customer_payments_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_customer_payments_customer_id` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`),
ADD CONSTRAINT `fk_customer_payments_exchange_id` FOREIGN KEY (`exchange_id`) REFERENCES `exchanges` (`id`),
ADD CONSTRAINT `fk_customer_payments_financial_account_id` FOREIGN KEY (`financial_account_id`) REFERENCES `financial_accounts` (`id`),
ADD CONSTRAINT `fk_customer_payments_journal_entry_id` FOREIGN KEY (`journal_entry_id`) REFERENCES `journal_entries` (`id`),
ADD CONSTRAINT `fk_customer_payments_payment_method_id` FOREIGN KEY (`payment_method_id`) REFERENCES `payment_methods` (`id`),
ADD CONSTRAINT `fk_customer_payments_repair_job_id` FOREIGN KEY (`repair_job_id`) REFERENCES `repair_jobs` (`id`),
ADD CONSTRAINT `fk_customer_payments_sale_id` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`),
ADD CONSTRAINT `fk_customer_payments_sales_return_id` FOREIGN KEY (`sales_return_id`) REFERENCES `sales_returns` (`id`),
ADD CONSTRAINT `fk_customer_payments_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_customer_payments_voided_by` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `day_closings`
--
ALTER TABLE `day_closings` ADD CONSTRAINT `fk_day_closings_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_day_closings_closed_by` FOREIGN KEY (`closed_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_day_closings_financial_account_id` FOREIGN KEY (`financial_account_id`) REFERENCES `financial_accounts` (`id`);

--
-- Constraints for table `device_intakes`
--
ALTER TABLE `device_intakes` ADD CONSTRAINT `fk_device_intakes_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_device_intakes_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_device_intakes_customer_id` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`),
ADD CONSTRAINT `fk_device_intakes_financial_account_id` FOREIGN KEY (`financial_account_id`) REFERENCES `financial_accounts` (`id`),
ADD CONSTRAINT `fk_device_intakes_inventory_unit_id` FOREIGN KEY (`inventory_unit_id`) REFERENCES `inventory_units` (`id`),
ADD CONSTRAINT `fk_device_intakes_journal_entry_id` FOREIGN KEY (`journal_entry_id`) REFERENCES `journal_entries` (`id`),
ADD CONSTRAINT `fk_device_intakes_payment_method_id` FOREIGN KEY (`payment_method_id`) REFERENCES `payment_methods` (`id`),
ADD CONSTRAINT `fk_device_intakes_product_id` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
ADD CONSTRAINT `fk_device_intakes_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_device_intakes_warehouse_id` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`),
ADD CONSTRAINT `fk_intake_wh_branch` FOREIGN KEY (`warehouse_id`, `branch_id`) REFERENCES `warehouses` (`id`, `branch_id`);

--
-- Constraints for table `document_sequences`
--
ALTER TABLE `document_sequences` ADD CONSTRAINT `fk_document_sequences_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`);

--
-- Constraints for table `exchanges`
--
ALTER TABLE `exchanges` ADD CONSTRAINT `fk_exchanges_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_exchanges_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_exchanges_cancelled_by` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_exchanges_customer_id` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`),
ADD CONSTRAINT `fk_exchanges_intake_id` FOREIGN KEY (`intake_id`) REFERENCES `device_intakes` (`id`),
ADD CONSTRAINT `fk_exchanges_journal_entry_id` FOREIGN KEY (`journal_entry_id`) REFERENCES `journal_entries` (`id`),
ADD CONSTRAINT `fk_exchanges_reversal_journal_entry_id` FOREIGN KEY (`reversal_journal_entry_id`) REFERENCES `journal_entries` (`id`),
ADD CONSTRAINT `fk_exchanges_sale_id` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`),
ADD CONSTRAINT `fk_exchanges_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `expenses`
--
ALTER TABLE `expenses` ADD CONSTRAINT `fk_expenses_approved_by` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_expenses_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_expenses_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_expenses_expense_category_id` FOREIGN KEY (`expense_category_id`) REFERENCES `expense_categories` (`id`),
ADD CONSTRAINT `fk_expenses_financial_account_id` FOREIGN KEY (`financial_account_id`) REFERENCES `financial_accounts` (`id`),
ADD CONSTRAINT `fk_expenses_journal_entry_id` FOREIGN KEY (`journal_entry_id`) REFERENCES `journal_entries` (`id`),
ADD CONSTRAINT `fk_expenses_payment_method_id` FOREIGN KEY (`payment_method_id`) REFERENCES `payment_methods` (`id`),
ADD CONSTRAINT `fk_expenses_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_expenses_voided_by` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `expense_categories`
--
ALTER TABLE `expense_categories` ADD CONSTRAINT `fk_expense_categories_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_expense_categories_gl_account_id` FOREIGN KEY (`gl_account_id`) REFERENCES `gl_accounts` (`id`),
ADD CONSTRAINT `fk_expense_categories_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `financial_accounts`
--
ALTER TABLE `financial_accounts` ADD CONSTRAINT `fk_financial_accounts_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_financial_accounts_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_financial_accounts_gl_account_id` FOREIGN KEY (`gl_account_id`) REFERENCES `gl_accounts` (`id`),
ADD CONSTRAINT `fk_financial_accounts_payment_method_id` FOREIGN KEY (`payment_method_id`) REFERENCES `payment_methods` (`id`),
ADD CONSTRAINT `fk_financial_accounts_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `fund_transfers`
--
ALTER TABLE `fund_transfers` ADD CONSTRAINT `fk_fund_transfers_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_fund_transfers_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_fund_transfers_from_account_id` FOREIGN KEY (`from_account_id`) REFERENCES `financial_accounts` (`id`),
ADD CONSTRAINT `fk_fund_transfers_handled_by_user_id` FOREIGN KEY (`handled_by_user_id`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_fund_transfers_journal_entry_id` FOREIGN KEY (`journal_entry_id`) REFERENCES `journal_entries` (`id`),
ADD CONSTRAINT `fk_fund_transfers_to_account_id` FOREIGN KEY (`to_account_id`) REFERENCES `financial_accounts` (`id`),
ADD CONSTRAINT `fk_fund_transfers_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_fund_transfers_voided_by` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `gl_accounts`
--
ALTER TABLE `gl_accounts` ADD CONSTRAINT `fk_gl_accounts_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_gl_accounts_parent_id` FOREIGN KEY (`parent_id`) REFERENCES `gl_accounts` (`id`),
ADD CONSTRAINT `fk_gl_accounts_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `import_batches`
--
ALTER TABLE `import_batches` ADD CONSTRAINT `fk_import_batches_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_import_batches_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_import_batches_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `inventory_units`
--
ALTER TABLE `inventory_units` ADD CONSTRAINT `fk_inventory_units_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_inventory_units_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_inventory_units_product_id` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
ADD CONSTRAINT `fk_inventory_units_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_inventory_units_warehouse_id` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`);

--
-- Constraints for table `journal_entries`
--
ALTER TABLE `journal_entries` ADD CONSTRAINT `fk_journal_entries_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_journal_entries_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_journal_entries_reversal_of_id` FOREIGN KEY (`reversal_of_id`) REFERENCES `journal_entries` (`id`);

--
-- Constraints for table `journal_lines`
--
ALTER TABLE `journal_lines` ADD CONSTRAINT `fk_journal_lines_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_journal_lines_customer_id` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`),
ADD CONSTRAINT `fk_journal_lines_financial_account_id` FOREIGN KEY (`financial_account_id`) REFERENCES `financial_accounts` (`id`),
ADD CONSTRAINT `fk_journal_lines_gl_account_id` FOREIGN KEY (`gl_account_id`) REFERENCES `gl_accounts` (`id`),
ADD CONSTRAINT `fk_journal_lines_journal_entry_id` FOREIGN KEY (`journal_entry_id`) REFERENCES `journal_entries` (`id`),
ADD CONSTRAINT `fk_journal_lines_supplier_id` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
ADD CONSTRAINT `fk_journal_lines_technician_id` FOREIGN KEY (`technician_id`) REFERENCES `technicians` (`id`);

--
-- Constraints for table `payment_allocations`
--
ALTER TABLE `payment_allocations` ADD CONSTRAINT `fk_payment_allocations_payment_id` FOREIGN KEY (`payment_id`) REFERENCES `customer_payments` (`id`) ON DELETE CASCADE,
ADD CONSTRAINT `fk_payment_allocations_sale_id` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`);

--
-- Constraints for table `products`
--
ALTER TABLE `products` ADD CONSTRAINT `fk_products_brand_id` FOREIGN KEY (`brand_id`) REFERENCES `brands` (`id`),
ADD CONSTRAINT `fk_products_category_id` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`),
ADD CONSTRAINT `fk_products_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_products_default_supplier_id` FOREIGN KEY (`default_supplier_id`) REFERENCES `suppliers` (`id`),
ADD CONSTRAINT `fk_products_unit_id` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`),
ADD CONSTRAINT `fk_products_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `product_price_history`
--
ALTER TABLE `product_price_history` ADD CONSTRAINT `fk_product_price_history_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_product_price_history_changed_by` FOREIGN KEY (`changed_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_product_price_history_product_id` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`);

--
-- Constraints for table `purchases`
--
ALTER TABLE `purchases` ADD CONSTRAINT `fk_purchases_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_purchases_cancelled_by` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_purchases_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_purchases_journal_entry_id` FOREIGN KEY (`journal_entry_id`) REFERENCES `journal_entries` (`id`),
ADD CONSTRAINT `fk_purchases_supplier_id` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
ADD CONSTRAINT `fk_purchases_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_purchases_warehouse_id` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`),
ADD CONSTRAINT `fk_purchases_wh_branch` FOREIGN KEY (`warehouse_id`, `branch_id`) REFERENCES `warehouses` (`id`, `branch_id`);

--
-- Constraints for table `purchase_items`
--
ALTER TABLE `purchase_items` ADD CONSTRAINT `fk_purchase_items_product_id` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
ADD CONSTRAINT `fk_purchase_items_purchase_id` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `purchase_returns`
--
ALTER TABLE `purchase_returns` ADD CONSTRAINT `fk_purchase_returns_approved_by` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_purchase_returns_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_purchase_returns_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_purchase_returns_journal_entry_id` FOREIGN KEY (`journal_entry_id`) REFERENCES `journal_entries` (`id`),
ADD CONSTRAINT `fk_purchase_returns_purchase_id` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`),
ADD CONSTRAINT `fk_purchase_returns_supplier_id` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
ADD CONSTRAINT `fk_purchase_returns_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_purchase_returns_warehouse_id` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`),
ADD CONSTRAINT `fk_purret_wh_branch` FOREIGN KEY (`warehouse_id`, `branch_id`) REFERENCES `warehouses` (`id`, `branch_id`);

--
-- Constraints for table `purchase_return_items`
--
ALTER TABLE `purchase_return_items` ADD CONSTRAINT `fk_purchase_return_items_inventory_unit_id` FOREIGN KEY (`inventory_unit_id`) REFERENCES `inventory_units` (`id`),
ADD CONSTRAINT `fk_purchase_return_items_product_id` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
ADD CONSTRAINT `fk_purchase_return_items_purchase_item_id` FOREIGN KEY (`purchase_item_id`) REFERENCES `purchase_items` (`id`),
ADD CONSTRAINT `fk_purchase_return_items_return_id` FOREIGN KEY (`return_id`) REFERENCES `purchase_returns` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `quotations`
--
ALTER TABLE `quotations` ADD CONSTRAINT `fk_quotations_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_quotations_converted_sale_id` FOREIGN KEY (`converted_sale_id`) REFERENCES `sales` (`id`),
ADD CONSTRAINT `fk_quotations_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_quotations_customer_id` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`),
ADD CONSTRAINT `fk_quotations_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `quotation_items`
--
ALTER TABLE `quotation_items` ADD CONSTRAINT `fk_quotation_items_product_id` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
ADD CONSTRAINT `fk_quotation_items_quotation_id` FOREIGN KEY (`quotation_id`) REFERENCES `quotations` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `repair_jobs`
--
ALTER TABLE `repair_jobs` ADD CONSTRAINT `fk_repair_jobs_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_repair_jobs_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_repair_jobs_customer_id` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`),
ADD CONSTRAINT `fk_repair_jobs_device_intake_id` FOREIGN KEY (`device_intake_id`) REFERENCES `device_intakes` (`id`),
ADD CONSTRAINT `fk_repair_jobs_repair_service_id` FOREIGN KEY (`repair_service_id`) REFERENCES `repair_services` (`id`),
ADD CONSTRAINT `fk_repair_jobs_sale_id` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`),
ADD CONSTRAINT `fk_repair_jobs_technician_id` FOREIGN KEY (`technician_id`) REFERENCES `technicians` (`id`),
ADD CONSTRAINT `fk_repair_jobs_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `repair_job_parts`
--
ALTER TABLE `repair_job_parts` ADD CONSTRAINT `fk_repair_job_parts_inventory_unit_id` FOREIGN KEY (`inventory_unit_id`) REFERENCES `inventory_units` (`id`),
ADD CONSTRAINT `fk_repair_job_parts_product_id` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
ADD CONSTRAINT `fk_repair_job_parts_repair_job_id` FOREIGN KEY (`repair_job_id`) REFERENCES `repair_jobs` (`id`) ON DELETE CASCADE,
ADD CONSTRAINT `fk_repair_job_parts_warehouse_id` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`);

--
-- Constraints for table `repair_services`
--
ALTER TABLE `repair_services` ADD CONSTRAINT `fk_repair_services_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_repair_services_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `roles`
--
ALTER TABLE `roles` ADD CONSTRAINT `fk_roles_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_roles_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `role_limits`
--
ALTER TABLE `role_limits` ADD CONSTRAINT `fk_role_limits_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_role_limits_role_id` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
ADD CONSTRAINT `fk_role_limits_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `role_permissions`
--
ALTER TABLE `role_permissions` ADD CONSTRAINT `fk_role_permissions_permission_id` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE,
ADD CONSTRAINT `fk_role_permissions_role_id` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `sales`
--
ALTER TABLE `sales` ADD CONSTRAINT `fk_sales_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_sales_cancelled_by` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_sales_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_sales_customer_id` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`),
ADD CONSTRAINT `fk_sales_journal_entry_id` FOREIGN KEY (`journal_entry_id`) REFERENCES `journal_entries` (`id`),
ADD CONSTRAINT `fk_sales_quotation_id` FOREIGN KEY (`quotation_id`) REFERENCES `quotations` (`id`),
ADD CONSTRAINT `fk_sales_repair_job_id` FOREIGN KEY (`repair_job_id`) REFERENCES `repair_jobs` (`id`),
ADD CONSTRAINT `fk_sales_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_sales_warehouse_id` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`),
ADD CONSTRAINT `fk_sales_wh_branch` FOREIGN KEY (`warehouse_id`, `branch_id`) REFERENCES `warehouses` (`id`, `branch_id`);

--
-- Constraints for table `sales_returns`
--
ALTER TABLE `sales_returns` ADD CONSTRAINT `fk_sales_returns_approved_by` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_sales_returns_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_sales_returns_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_sales_returns_customer_id` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`),
ADD CONSTRAINT `fk_sales_returns_journal_entry_id` FOREIGN KEY (`journal_entry_id`) REFERENCES `journal_entries` (`id`),
ADD CONSTRAINT `fk_sales_returns_sale_id` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`),
ADD CONSTRAINT `fk_sales_returns_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `sales_return_items`
--
ALTER TABLE `sales_return_items` ADD CONSTRAINT `fk_sales_return_items_inventory_unit_id` FOREIGN KEY (`inventory_unit_id`) REFERENCES `inventory_units` (`id`),
ADD CONSTRAINT `fk_sales_return_items_product_id` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
ADD CONSTRAINT `fk_sales_return_items_return_id` FOREIGN KEY (`return_id`) REFERENCES `sales_returns` (`id`) ON DELETE CASCADE,
ADD CONSTRAINT `fk_sales_return_items_sale_item_id` FOREIGN KEY (`sale_item_id`) REFERENCES `sale_items` (`id`);

--
-- Constraints for table `sale_items`
--
ALTER TABLE `sale_items` ADD CONSTRAINT `fk_sale_items_inventory_unit_id` FOREIGN KEY (`inventory_unit_id`) REFERENCES `inventory_units` (`id`),
ADD CONSTRAINT `fk_sale_items_product_id` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
ADD CONSTRAINT `fk_sale_items_repair_service_id` FOREIGN KEY (`repair_service_id`) REFERENCES `repair_services` (`id`),
ADD CONSTRAINT `fk_sale_items_sale_id` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `stock_adjustments`
--
ALTER TABLE `stock_adjustments` ADD CONSTRAINT `fk_stock_adjustments_approved_by` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_stock_adjustments_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_stock_adjustments_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_stock_adjustments_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_stock_adjustments_warehouse_id` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`),
ADD CONSTRAINT `fk_stockadj_wh_branch` FOREIGN KEY (`warehouse_id`, `branch_id`) REFERENCES `warehouses` (`id`, `branch_id`);

--
-- Constraints for table `stock_adjustment_items`
--
ALTER TABLE `stock_adjustment_items` ADD CONSTRAINT `fk_stock_adjustment_items_adjustment_id` FOREIGN KEY (`adjustment_id`) REFERENCES `stock_adjustments` (`id`) ON DELETE CASCADE,
ADD CONSTRAINT `fk_stock_adjustment_items_inventory_unit_id` FOREIGN KEY (`inventory_unit_id`) REFERENCES `inventory_units` (`id`),
ADD CONSTRAINT `fk_stock_adjustment_items_product_id` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`);

--
-- Constraints for table `stock_balances`
--
ALTER TABLE `stock_balances` ADD CONSTRAINT `fk_stock_balances_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_stock_balances_product_id` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
ADD CONSTRAINT `fk_stock_balances_warehouse_id` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`),
ADD CONSTRAINT `fk_stock_balances_wh_branch` FOREIGN KEY (`warehouse_id`, `branch_id`) REFERENCES `warehouses` (`id`, `branch_id`);

--
-- Constraints for table `stock_movements`
--
ALTER TABLE `stock_movements` ADD CONSTRAINT `fk_stock_movements_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_stock_movements_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_stock_movements_inventory_unit_id` FOREIGN KEY (`inventory_unit_id`) REFERENCES `inventory_units` (`id`),
ADD CONSTRAINT `fk_stock_movements_product_id` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
ADD CONSTRAINT `fk_stock_movements_warehouse_id` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`),
ADD CONSTRAINT `fk_stockmov_wh_branch` FOREIGN KEY (`warehouse_id`, `branch_id`) REFERENCES `warehouses` (`id`, `branch_id`);

--
-- Constraints for table `stock_transfers`
--
ALTER TABLE `stock_transfers` ADD CONSTRAINT `fk_stock_transfers_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_stock_transfers_dispatched_by` FOREIGN KEY (`dispatched_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_stock_transfers_from_branch_id` FOREIGN KEY (`from_branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_stock_transfers_from_warehouse_id` FOREIGN KEY (`from_warehouse_id`) REFERENCES `warehouses` (`id`),
ADD CONSTRAINT `fk_stock_transfers_received_by` FOREIGN KEY (`received_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_stock_transfers_to_branch_id` FOREIGN KEY (`to_branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_stock_transfers_to_warehouse_id` FOREIGN KEY (`to_warehouse_id`) REFERENCES `warehouses` (`id`),
ADD CONSTRAINT `fk_stock_transfers_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_transfer_from_wh` FOREIGN KEY (`from_warehouse_id`, `from_branch_id`) REFERENCES `warehouses` (`id`, `branch_id`),
ADD CONSTRAINT `fk_transfer_to_wh` FOREIGN KEY (`to_warehouse_id`, `to_branch_id`) REFERENCES `warehouses` (`id`, `branch_id`);

--
-- Constraints for table `stock_transfer_items`
--
ALTER TABLE `stock_transfer_items` ADD CONSTRAINT `fk_stock_transfer_items_inventory_unit_id` FOREIGN KEY (`inventory_unit_id`) REFERENCES `inventory_units` (`id`),
ADD CONSTRAINT `fk_stock_transfer_items_product_id` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
ADD CONSTRAINT `fk_stock_transfer_items_transfer_id` FOREIGN KEY (`transfer_id`) REFERENCES `stock_transfers` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `suppliers`
--
ALTER TABLE `suppliers` ADD CONSTRAINT `fk_suppliers_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_suppliers_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `supplier_payments`
--
ALTER TABLE `supplier_payments` ADD CONSTRAINT `fk_supplier_payments_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_supplier_payments_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_supplier_payments_financial_account_id` FOREIGN KEY (`financial_account_id`) REFERENCES `financial_accounts` (`id`),
ADD CONSTRAINT `fk_supplier_payments_journal_entry_id` FOREIGN KEY (`journal_entry_id`) REFERENCES `journal_entries` (`id`),
ADD CONSTRAINT `fk_supplier_payments_payment_method_id` FOREIGN KEY (`payment_method_id`) REFERENCES `payment_methods` (`id`),
ADD CONSTRAINT `fk_supplier_payments_purchase_id` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`),
ADD CONSTRAINT `fk_supplier_payments_purchase_return_id` FOREIGN KEY (`purchase_return_id`) REFERENCES `purchase_returns` (`id`),
ADD CONSTRAINT `fk_supplier_payments_supplier_id` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
ADD CONSTRAINT `fk_supplier_payments_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_supplier_payments_voided_by` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `supplier_payment_allocations`
--
ALTER TABLE `supplier_payment_allocations` ADD CONSTRAINT `fk_supplier_payment_allocations_payment_id` FOREIGN KEY (`payment_id`) REFERENCES `supplier_payments` (`id`) ON DELETE CASCADE,
ADD CONSTRAINT `fk_supplier_payment_allocations_purchase_id` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`);

--
-- Constraints for table `technicians`
--
ALTER TABLE `technicians` ADD CONSTRAINT `fk_technicians_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_technicians_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_technicians_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_technicians_user_id` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);

--
-- Constraints for table `technician_ledger`
--
ALTER TABLE `technician_ledger` ADD CONSTRAINT `fk_technician_ledger_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_technician_ledger_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_technician_ledger_financial_account_id` FOREIGN KEY (`financial_account_id`) REFERENCES `financial_accounts` (`id`),
ADD CONSTRAINT `fk_technician_ledger_repair_job_id` FOREIGN KEY (`repair_job_id`) REFERENCES `repair_jobs` (`id`),
ADD CONSTRAINT `fk_technician_ledger_technician_id` FOREIGN KEY (`technician_id`) REFERENCES `technicians` (`id`);

--
-- Constraints for table `units`
--
ALTER TABLE `units` ADD CONSTRAINT `fk_units_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_units_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `users`
--
ALTER TABLE `users` ADD CONSTRAINT `fk_users_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_users_default_branch_id` FOREIGN KEY (`default_branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_users_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `user_branch_roles`
--
ALTER TABLE `user_branch_roles` ADD CONSTRAINT `fk_user_branch_roles_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_user_branch_roles_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_user_branch_roles_role_id` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`),
ADD CONSTRAINT `fk_user_branch_roles_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_user_branch_roles_user_id` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `warehouses`
--
ALTER TABLE `warehouses` ADD CONSTRAINT `fk_warehouses_branch_id` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
ADD CONSTRAINT `fk_warehouses_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
ADD CONSTRAINT `fk_warehouses_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;

/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;

/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;