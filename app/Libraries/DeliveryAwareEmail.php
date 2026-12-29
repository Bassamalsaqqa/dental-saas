<?php

namespace App\Libraries;

use CodeIgniter\Email\Email;

/** Track only the outcome of DATA. Never expose the SMTP transcript to the ledger. */
class DeliveryAwareEmail extends Email
{
    private bool $awaitingResult = false;
    private ?string $outcome = null;

    public function send($autoClear = true)
    {
        $this->awaitingResult = false;
        $this->outcome = null;
        return parent::send($autoClear);
    }

    protected function sendCommand($cmd, $data = '')
    {
        $ok = parent::sendCommand($cmd, $data);
        if ($cmd === 'data' && $ok) {
            // From this point the server may have accepted the entire message.
            $this->awaitingResult = true;
            $this->outcome = 'SMTP_OUTCOME_UNKNOWN';
        }
        return $ok;
    }

    protected function getSMTPData()
    {
        $reply = parent::getSMTPData();
        if ($this->awaitingResult) {
            $this->awaitingResult = false;
            // A truncated line or continuation is not a final reply. QUIT cannot settle DATA.
            if (preg_match('/\A(250|[45]\d{2})(?:-[^\r\n]*\r\n\1)*(?: [^\r\n]*)?\r\n\z/', $reply, $match)) {
                $this->outcome = $match[1] === '250' ? 'SMTP_ACCEPTED' : 'SMTP_REJECTED';
            }
        }
        return $reply;
    }

    public function dataOutcome(): ?string
    {
        return $this->outcome;
    }
}
