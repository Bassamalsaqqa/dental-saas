<?php
namespace Tests\Unit;
use PHPUnit\Framework\TestCase;
final class ValidationRedirectSerializationTest extends TestCase
{
    public function testInvalidControllersFlashSerializableArraysAndPasswordDoesNotRetainInput(): void
    {
        foreach (['profile','password','transfer'] as $scenario) {
            $output=shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__).'/_support/fixtures/ValidationRedirect.php').' '.escapeshellarg($scenario));
            self::assertIsString($output);
            $result=json_decode($output,true,512,JSON_THROW_ON_ERROR);
            self::assertSame(['errors'=>['amount'=>'Synthetic <invalid>']],$result['flash']);
            self::assertSame($scenario!=='password',$result['input']);
        }
    }
    public function testFailureUsesLocalizedTextAndRestoresOnlyContactFields(): void
    {
        foreach (['en','ar'] as $locale) {
            foreach (['profile-fail'=>'profileNotSaved', 'password-wrong-fail'=>'passwordIncorrect',
                'password-save-fail'=>'passwordNotSaved'] as $case=>$label) {
                $raw = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__).'/_support/fixtures/ValidationRedirect.php')
                    .' '.escapeshellarg($case).' '.$locale);
                self::assertIsString($raw);
                self::assertStringNotContainsString('private-diagnostic', $raw);
                $response = json_decode($raw,true,512,JSON_THROW_ON_ERROR);
                $message = lang('CredentialForm.'.$label, [], $locale);
                self::assertSame($case==='password-wrong-fail' ? ['errors'=>['current_password'=>$message]] : ['error'=>$message],
                    $response['flash']);
                self::assertSame($case==='profile-fail' ? ['first_name','last_name','email','phone'] : [], $response['retained']);
            }
        }
    }

    public function testActualValidatorCannotBeJsonConsumedAsPublicErrors(): void
    {
        $validation=\Config\Services::validation(null,false);
        $validation->setError('amount','Synthetic invalid amount');
        self::assertSame([],json_decode(json_encode($validation),true));
        self::assertSame(['amount'=>'Synthetic invalid amount'],unserialize(serialize($validation->getErrors())));
    }
    public function testTransferDisplaysEscapedRedirectErrorsInBothLocales(): void
    {
        foreach(['en','ar'] as $locale) {
            $html=shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__).'/_support/fixtures/ValidationRedirect.php').' render-transfer '.$locale);
            self::assertStringContainsString($locale==='ar'?'قيمة غير صالحة':'Invalid amount',$html);
            self::assertStringContainsString('&lt;unsafe&gt;',$html);
            self::assertStringNotContainsString('<unsafe>',$html);
            self::assertStringContainsString('role="alert"',$html);
        }
    }
    public function testRemainingBoundedProducersUseErrorArrays(): void
    {
        foreach(['Profile','RoleController','Finance'] as $name) {
            $source=file_get_contents(APPPATH.'Controllers/'.$name.'.php');
            self::assertStringNotContainsString("with('validation', \$this->validator)",$source);
            self::assertStringContainsString("with('errors', \$this->validator->getErrors())",$source);
        }
    }
}
