<?php
$validation = $validation ?? null;
$fieldErrors = is_array($errors ?? null) ? $errors : (function_exists('session') && is_array(session('errors')) ? session('errors') : []);
if ($validation instanceof \CodeIgniter\Validation\ValidationInterface) {
    $fieldErrors = array_merge($fieldErrors, $validation->getErrors());
}
// Keep the original partial contract for legacy hosts while using the same intake fields.
$studioFormErrors = $fieldErrors;
$studioEditing = false;
$studioPatient = [];
$legacyIntake = true;
require __DIR__ . '/studio_create_fields.php';
