<?php
namespace Tests\Unit;
use PHPUnit\Framework\TestCase;
final class ValidationRedirectSerializationTest extends TestCase
{
    public function testInvalidControllersStoreSerializableRetryTempdataAndExcludePasswords(): void
    {
        $expected = [
            'profile' => [
                'path' => 'profile',
                'errors' => ['amount' => 'Synthetic <invalid>'],
                'retained' => ['first_name', 'last_name', 'phone', 'email'],
                'input' => true,
            ],
            'password' => [
                'path' => 'profile',
                'errors' => ['amount' => 'Synthetic <invalid>'],
                'retained' => [],
                'input' => false,
            ],
            'transfer' => [
                'path' => 'finance/transfers',
                'errors' => ['amount' => 'Finance.creationFields.amount'],
                'retained' => ['from_account', 'to_account', 'amount', 'transfer_date', 'transfer_type', 'notes', 'request_key', 'expected_currency'],
                'input' => true,
            ],
        ];
        foreach ($expected as $scenario => $contract) {
            $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/_support/fixtures/ValidationRedirect.php') . ' ' . escapeshellarg($scenario));
            self::assertIsString($output);
            $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame([], $result['flash'], "$scenario must use FormRetry tempdata instead of legacy flash");
            self::assertStringStartsWith('/' . $contract['path'] . '?retry=', $result['location']);
            self::assertSame($contract['path'], $result['retry']['path']);
            self::assertSame($contract['errors'], $result['retry']['errors']);
            self::assertSame($contract['input'], $result['input']);
            self::assertSame($contract['retained'], $result['retained']);
            if ($scenario === 'password') {
                self::assertSame([], $result['retry']['draft']);
                self::assertNull($result['retry']['reviewed']);
                self::assertStringNotContainsString('synthetic-current_password', $output);
                self::assertStringNotContainsString('synthetic-new_password', $output);
                self::assertStringNotContainsString('synthetic-confirm_password', $output);
            }
            if ($scenario === 'profile') {
                self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', (string) ($result['retry']['reviewed'] ?? ''));
            }
        }
    }

    public function testFailureUsesLocalizedTextAndRestoresOnlyContactFields(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach ([
                'profile-fail' => 'profileNotSaved',
                'password-wrong-fail' => 'passwordIncorrect',
                'password-save-fail' => 'passwordNotSaved',
            ] as $case => $label) {
                $raw = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/_support/fixtures/ValidationRedirect.php')
                    . ' ' . escapeshellarg($case) . ' ' . $locale);
                self::assertIsString($raw);
                self::assertStringNotContainsString('private-diagnostic', $raw);
                self::assertStringNotContainsString('synthetic-current_password', $raw);
                self::assertStringNotContainsString('synthetic-new_password', $raw);
                self::assertStringNotContainsString('synthetic-confirm_password', $raw);
                $response = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                $message = lang('CredentialForm.' . $label, [], $locale);
                self::assertSame([], $response['flash']);
                self::assertStringStartsWith('/profile?retry=', $response['location']);
                self::assertSame('profile', $response['retry']['path']);
                if ($case === 'password-wrong-fail') {
                    self::assertSame(['current_password' => $message], $response['retry']['errors']);
                    self::assertNull($response['retry']['error']);
                } else {
                    self::assertSame([], $response['retry']['errors']);
                    self::assertSame($message, $response['retry']['error']);
                }
                self::assertSame($case === 'profile-fail' ? ['first_name', 'last_name', 'phone', 'email'] : [], $response['retained']);
            }
        }
    }

    public function testActualValidatorCannotBeJsonConsumedAsPublicErrors(): void
    {
        $validation = \Config\Services::validation(null, false);
        $validation->setError('amount', 'Synthetic invalid amount');
        self::assertSame([], json_decode(json_encode($validation), true));
        self::assertSame(['amount' => 'Synthetic invalid amount'], unserialize(serialize($validation->getErrors())));
    }

    public function testTransferDisplaysEscapedRedirectErrorsInBothLocales(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $html = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/_support/fixtures/ValidationRedirect.php') . ' render-transfer ' . $locale);
            self::assertIsString($html);
            self::assertStringContainsString($locale === 'ar' ? 'قيمة غير صالحة' : 'Invalid amount', $html);
            self::assertStringContainsString('&lt;unsafe&gt;', $html);
            self::assertStringNotContainsString('<unsafe>', $html);
            self::assertStringContainsString('Draft &lt;note&gt;', $html);
            self::assertStringNotContainsString('Draft <note>', $html);
            self::assertStringContainsString('name="expected_currency" value="ILS"', $html);
            self::assertStringContainsString('<bdi dir="ltr">ILS</bdi>', $html);
            self::assertStringContainsString('role="alert"', $html);
            self::assertSame(1, substr_count($html, 'name="rendered_context"'));
        }
    }

    public function testRemainingBoundedProducersUseErrorArrays(): void
    {
        foreach (['Profile', 'RoleController', 'Finance'] as $name) {
            $source = file_get_contents(APPPATH . 'Controllers/' . $name . '.php');
            self::assertIsString($source);
            self::assertStringNotContainsString("with('validation', \$this->validator)", $source);
            self::assertStringNotContainsString("with('errors', \$this->validator)", $source);
            self::assertStringNotContainsString('FormRetry::issue($this->validator', $source);
            self::assertStringContainsString('$this->validator->getErrors()', $source);
        }
    }
}
