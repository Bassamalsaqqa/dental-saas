<?php
namespace Config;
use CodeIgniter\Config\BaseConfig;
class FinanceCheckout extends BaseConfig
{
    // Additive schema and separate release/activation authorization are required.
    public bool $enabled = false;
    // Enables new receipt link, move, release, refund and void writes
    // (env: financecheckout.receiptLinksEnabled — CI4 BaseConfig lowercases the short prefix;
    // camelCase financeCheckout.receiptLinksEnabled is silently ignored).
    // Readers always honor posted history regardless of this switch.
    public bool $receiptLinksEnabled = false;
    // Server-attested clinic intervals only. Missing configuration keeps reviews read-only.
    public array $bookingHistory = [];
}
