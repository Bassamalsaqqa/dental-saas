<?php
namespace Config;
use CodeIgniter\Config\BaseConfig;
class FinanceCheckout extends BaseConfig
{
    // Additive schema and separate release/activation authorization are required.
    public bool $enabled = false;
    // Enables new receipt link, move, release, refund and void writes (env: financeCheckout.receiptLinksEnabled).
    // Readers always honor posted history regardless of this switch.
    public bool $receiptLinksEnabled = false;
}
