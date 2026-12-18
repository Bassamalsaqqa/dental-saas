<?php

// Review scripts copy textContent into the final dialog. Keep both directional
// isolates in the text itself, including when the clinic name contains controls.
function clinic_review_label(int $id, string $name): string
{
    $name = preg_replace('/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $name);
    return "\u{2066}#{$id}\u{2069} · \u{2068}{$name}\u{2069}";
}
