<?php
// Compatibility entry point for ordinary staff creation only.
echo view('users/partials/studio_form', [
    'userEditing' => false,
    'doctorOnly' => false,
    'editedUser' => null,
    'defaultRole' => '',
    'roles' => $roles ?? [],
    'departments' => $departments ?? [],
    'roleReviews' => $roleReviews ?? [],
    'roleChoices' => [],
    'doctorDuties' => [],
]);
