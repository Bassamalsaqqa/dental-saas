<?php
// CLI-only synthetic search responses for both controller contracts.
namespace CodeIgniter {
    if (PHP_SAPI !== 'cli') exit;
    class Controller {
        protected $request;
        protected $response;
    }
}

namespace {
    require __DIR__ . '/../../../app/Controllers/Api/V1/Search.php';
    require __DIR__ . '/../../../app/Controllers/Api/Search.php';

    trait SearchFixture {
        public function __construct() {
            $this->patientModel = $this->request = $this->response = $this;
        }
        protected function getClinicIdOrError() { return [7, null]; }
        public function getGet($key) { return null; }
        public function setJSON($data) { return $data; }
        public function select($fields) {
            if ($fields !== 'id, patient_id, first_name, last_name, phone') throw new RuntimeException('Picker fields changed');
            return $this;
        }
        public function countSearchPatientsByClinic(...$args) {
            throw new RuntimeException('Short first page already has the exact count');
        }
        public function searchPatientsByClinic(...$args) {
            if ($args !== [7, null, 20, 0]) throw new RuntimeException('Search scope changed');
            $common = ['first_name'=>'اختبار', 'last_name'=>'Test', 'phone'=>'+970 000-0123', 'email'=>'hidden@example.invalid'];
            return [
                ['id'=>101, 'patient_id'=>'PAT9002'] + $common,
                ['id'=>102, 'patient_id'=>'PAT9001'] + $common,
                ['id'=>103, 'phone'=>null, 'first_name'=>'Test', 'last_name'=>'اختبار'],
            ];
        }
    }

    $public = (new class extends App\Controllers\Api\V1\Search { use SearchFixture; })->patients();
    $session = (new class extends App\Controllers\Api\Search { use SearchFixture; })->patients();
    $expected = ['results'=>[], 'total'=>3, 'pagination'=>['more'=>false]];
    foreach ([101,102,103] as $id) {
        $expected['results'][] = ['id'=>$id, 'text'=>$id === 103 ? 'Test اختبار (No Phone)' : 'اختبار Test (+970 000-0123)', 'value'=>$id];
    }
    if ($public !== $expected) throw new RuntimeException('Public search contract changed');
    foreach (['PAT9002','PAT9001',''] as $index=>$code) $expected['results'][$index]['patient_code'] = $code;
    if ($session !== $expected) throw new RuntimeException('Session search contract changed');
    echo json_encode($session, JSON_THROW_ON_ERROR);
}
