<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\FormRetry;
use App\Libraries\ProviderDisplayLabel;
use App\Libraries\SettlementReview;
use App\Models\AppointmentModel;
use App\Models\InventoryModel;
use App\Models\PatientModel;
use App\Services\AppointmentSchedulingService;
use App\Services\ClinicAssistantLanguage as Language;
use App\Services\ClinicAssistantReads;
use App\Services\ReportSnapshot;
use App\Services\ClinicAssistantSession as Conversation;
use App\Services\ClinicSchedulingSettings;
use App\Services\ClinicTemporalPolicyService;
use App\Services\FinanceBookedCurrency;
use App\Services\FinanceCashReadService;
use App\Services\FinanceObligationReadService;
use App\Services\FinanceSettlementRequestService;
use App\Services\FinanceTreasuryService;
use App\Services\PlanGuard;
use App\Services\ProviderDirectoryService;
use App\Services\ReceiptAllocation;

final class ClinicAssistant extends BaseController
{
    public function index()
    {
        if (!Conversation::current()) throw new \CodeIgniter\Exceptions\PageNotFoundException();
        $this->response->setHeader('Cache-Control', 'private, no-store');
        return $this->view('dashboard/assistant', ['title'=>lang('Assistant.title')]);
    }

    public function turn()
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        try {
            $context = Conversation::current();
            if (!$context || $this->request->getPost('marker') !== $context['marker']) {
                return $this->response->setStatusCode(403)->setJSON(['error'=>'context']);
            }
            $result = $this->answer($context);
            return $this->response->setJSON($result + ['csrf_token'=>csrf_hash()]);
        } catch (\Throwable) {
            Conversation::clear();
            return $this->response->setStatusCode(409)->setJSON(['text'=>lang('Assistant.unavailable'),'csrf_token'=>csrf_hash()]);
        }
    }

    private function answer(array $context): array
    {
        $db = db_connect();
        $clinic = $context['clinic'];
        $now = ClinicTemporalPolicyService::now((new ClinicSchedulingSettings($db))->timezone($clinic));
        $day = $now->format('Y-m-d');
        $ar = $this->request->getLocale() === 'ar';
        $previous = Conversation::read($context, $day);
        $token = $this->request->getPost('token') ?? '';
        $choice = $this->request->getPost('choice');
        $text = $this->request->getPost('message');
        if ((!is_string($token) || !hash_equals($previous['token'] ?? '', $token)) && $text !== '') return ['text'=>lang('Assistant.expired')];
        if ($text === '') {
            Conversation::clear();
            return Conversation::reconcile($context, $this->request->getPost('acknowledged'))
                ?? ['text'=>lang('Assistant.cleared')];
        }
        $document = $this->request->getPost('document');
        if ($document !== null) {
            if (!is_array($document) || $choice !== null || $text !== null
                || ($previous['query']['intent'] ?? null) !== 'purchase'
                || !Conversation::allows($context['grants'], 'purchase')) return ['text'=>lang('Assistant.denied')];
            try {
                $result = \App\Services\ClinicPurchaseDraft::review($db, $clinic, $previous['query'], $document, $day);
            } catch (\DomainException) {
                return ['text'=>lang('Assistant.documentCheck'), 'token'=>$token, 'document'=>true];
            }
            Conversation::clear();
            return $result;
        }
        if ($choice !== null) {
            if (!is_string($choice) || !isset($previous['choices'][$choice])) return ['text'=>lang('Assistant.expired')];
            $query = $previous['query'];
            $selected = $previous['choices'][$choice];
        } else {
            $query = Language::parse($text, $previous['query'] ?? []);
            $selected = [];
            if (!empty($query['edit']) && isset($previous['invoice']) && $query['name'] === $previous['query']['name']) {
                $selected = $previous['invoice'];
            }
        }
        Conversation::clear();
        $intent = $query['intent'];
        if (!Conversation::allows($context['grants'], $intent)) return ['text'=>lang('Assistant.denied')];
        if ($intent === 'payment') {
            $receipt = Conversation::reconcile($context, null);
            if ($receipt !== null) return $receipt;
        }
        $result = [];
        $state = ['query'=>$query];
        switch ($intent) {
            case 'cancel':
                return ['text'=>lang('Assistant.cleared')];
            case 'remaining':
            case 'tomorrow':
                $date = $intent === 'tomorrow' ? $now->modify('+1 day')->format('Y-m-d') : $day;
                $result = ['text'=>ClinicAssistantReads::visits(new AppointmentModel($db), $clinic, $now, $intent, $ar),
                    'path'=>base_url('appointment?date='.$date)];
                break;
            case 'report':
                if (!(new PlanGuard($db))->canAccessFinanceReports($clinic, true)) return ['text'=>lang('Assistant.denied')];
                $result = ReportSnapshot::read($db, static function () use ($db, $clinic, $query, $now, $ar, $selected): array {
                    $cash = new FinanceCashReadService($db);
                    $result = ['text'=>ClinicAssistantReads::report($query, $now, $ar,
                        fn($from,$to)=>$cash->patientReceiptsBetween($clinic, $from, $to),
                        static function ($date) use ($db, $clinic) {
                            $unit = (new FinanceBookedCurrency($db))->reportingUnit($clinic);
                            if (!$unit || $unit !== settings()->get('currency')) return null;
                            $due = (new FinanceObligationReadService($db))->patientSnapshot($clinic, $date, null)['summary']['balance_due_total'];
                            return $due === null ? null : number_format((float)$due, 2, '.', '') . ' ' . $unit;
                        })];
                    if ($selected) {
                        $result['text'] .= "\n".ClinicAssistantReads::dailyDetail($query, $now, $ar, $cash, $clinic);
                    }
                    return $result;
                });
                if (!$selected) {
                    $state['choices'] = [['button'=>lang('Assistant.dailyDetail')]];
                }
                break;
            case 'stock':
                $count = (new InventoryModel($db))->getListStatsByClinic($clinic)['low_stock_items'];
                $result = ['text'=>lang('Assistant.low').' · '.$count,'path'=>base_url('inventory/low-stock')];
                break;
            case 'purchase':
                $bill = $this->request->getPost('bill');
                if ($bill !== null) {
                    try {
                        $state['query']['importedQuantity'] = \App\Services\ClinicPurchaseDraft::verifyBill($query['total'], $bill);
                    } catch (\DomainException) {
                        return ['text'=>lang('Assistant.documentCheck')];
                    }
                }
                $unit = $query['currency'];
                if ($unit !== settings()->get('currency')) return ['text'=>lang('Assistant.unavailable')];
                $due = $query['paid'] === null ? lang('Assistant.unknown') : Language::amount($query['total']-$query['paid']).' '.$unit;
                $result = ['text'=>lang('Assistant.draft').' · '.Language::amount($query['total']).' '.$unit.' · '.lang('Assistant.due').' '.$due,
                    'document'=>$query['paid'] !== null];
                if ($query['paid'] === null) $result['text'] .= "\n".lang('Assistant.needPaid');
                break;
            case 'book':
                if ($query['after'] === null) {
                    $result = ['text'=>lang('Assistant.startTime')];
                    break;
                }
                // Fall through to the same patient selector once the time is explicit.
            case 'payment':
                $patients = (new PatientModel($db))->searchPatientsByClinic($clinic, $query['name'], 7);
                if (!$patients || count($patients) > 6) return ['text'=>lang('Assistant.refine')];
                $matches = [];
                foreach ($patients as $row) {
                    $label = trim($row['first_name'].' '.$row['last_name']).' · '.$row['patient_id'];
                    $matches[] = ['patient'=>(int)$row['id'],'label'=>$label];
                }
                if (!$selected) {
                    $state['choices'] = $matches;
                    $result = ['text'=>lang('Assistant.which')];
                    break;
                }
                $patient = array_intersect_key($selected, ['patient'=>1,'label'=>1]);
                if (!in_array($patient, $matches, true)) return ['text'=>lang('Assistant.expired')];
                $result = $intent === 'book'
                    ? $this->booking($clinic, $now->modify('+1 day')->format('Y-m-d'), $selected, $state)
                    : $this->payment($context, $day, $selected, $state);
                $result['patient'] = $patient['label'];
                break;
            default:
                if ($intent === 'clarify' && is_string($text) && Language::isPaymentRequest($text)) {
                    return ['text'=>lang(Conversation::allows($context['grants'], 'payment')
                        ? 'Assistant.clarifyPayment' : 'Assistant.denied')];
                }
                return ['text'=>lang('Assistant.clarify')];
        }
        if (isset($state['choices'])) $result['choices'] = array_column($state['choices'], 'button') ?: array_column($state['choices'], 'label');
        return $result + ['token'=>Conversation::save($context, $day, $state)];
    }

    private function booking(int $clinic, string $date, array $selected, array &$state): array
    {
        $query = $state['query'];
        $duration = $query['minutes'] ?? getAppointmentDuration();
        $directory = (new ProviderDirectoryService())->getBookingContext($clinic);
        $doctors = array_column($directory['providers'], 'name', 'user_id');
        $rooms = array_column($directory['rooms'], 'name', 'id');
        $slots = (new AppointmentSchedulingService())->availableSlots($clinic, $date, (int)$duration,
            requireBookableResources:true, intent:'upcoming', partialAdvice:true);
        $choices = [];
        foreach ($slots as $slot) {
            if ($slot['value'] < $query['after']) continue;
            foreach ($slot['available_provider_ids'] as $doctor) {
                if (!isset($doctors[$doctor]) || ($query['doctor'] !== '' && mb_stripos($doctors[$doctor], $query['doctor']) === false)) continue;
                foreach ($slot['available_room_ids'] as $room) {
                    if (!isset($rooms[$room])) continue;
                    $draft = ['patient_id'=>$selected['patient'],'appointment_date'=>$date,'appointment_time'=>$slot['value'],
                        'duration'=>$duration,'provider_user_id'=>$doctor,'room_id'=>$room];
                    $button = implode(' · ', [$date,$slot['value'],$duration.' '.lang('Assistant.minutes'),ProviderDisplayLabel::forOption($doctor, $doctors[$doctor]),$rooms[$room]]);
                    if (($selected['draft'] ?? null) === $draft && $selected['button'] === $button) {
                        $key = FormRetry::issue(session(), 'appointment/create', ['draft'=>$draft,'context'=>['return_to'=>'dashboard'],
                            'resume'=>null,'errors'=>[]], time()+600);
                        return ['text'=>$button."\n".lang('Assistant.review'),'path'=>base_url('appointment/create?retry='.$key)];
                    }
                    if (count($choices) < 6) $choices[] = compact('draft','button') + $selected;
                    if (count($choices) === 6 && !isset($selected['draft'])) break 3;
                }
            }
        }
        $state['choices'] = $choices;
        return ['text'=>lang($choices ? 'Assistant.chooseSlot' : 'Assistant.noSlots')];
    }

    private function payment(array $context, string $day, array $selected, array &$state): array
    {
        $clinic = $context['clinic'];
        $db = db_connect();
        $query = $state['query'];
        $positions = (new FinanceObligationReadService($db))->patientPositions($clinic, $selected['patient']);
        $choices = [];
        foreach ($positions as $id=>$row) {
            if ($row['invalid'] || $row['history_unknown'] || $row['currency'] !== $query['currency'] || $row['remaining'] <= 0) continue;
            $button = '#'.$id.' · '.number_format((float)$row['remaining'], 2, '.', '').' '.$row['currency'];
            $choices[] = ['invoice'=>$id,'button'=>$button] + $selected;
        }
        if (!in_array($selected, $choices, true)) {
            $state['choices'] = array_slice($choices, 0, 8);
            return ['text'=>lang($choices ? 'Assistant.invoice' : 'Assistant.noInvoice')];
        }
        $id = $selected['invoice'];
        try {
            $issued = SettlementReview::issue(new FinanceSettlementRequestService($db), $clinic, $context['actor'], 'payment', $id);
        } catch (\App\Services\FinanceSettlementConflict) {
            return ['text'=>lang('Assistant.check'),'path'=>base_url('finance/'.$id.'?review=payments#payment-history')];
        }
        $due = Language::cents($issued['facts']['due']);
        if (!empty($issued['booking_conflict']) || $issued['currency'] !== $query['currency'] || $due < $query['cents']) {
            return ['text'=>lang('Assistant.check'),'path'=>base_url('finance/'.$id)];
        }
        $credit = (new ReceiptAllocation($db))->creditOffer($clinic, $selected['patient'], [$id], positions:$positions);
        $notice = isset($credit['available']) ? "\n".lang('Assistant.credit').' '.$credit['available'].' '.$credit['unit'] : '';
        $account = (new FinanceTreasuryService())->defaultLiquidityAccount($query['method'], 'in');
        $wire = ['request_key'=>$issued['request_key'],'settlement_revision'=>$issued['settlement_revision'],
            'amount'=>Language::amount($query['cents']),'payment_date'=>$day,'currency'=>$query['currency'],
            'payment_method'=>$query['method'],'liquidity_account'=>$account];
        $state['invoice'] = $selected;
        $state['wire'] = $wire;
        return ['text'=>implode(' · ', ['#'.$id,$day,$wire['amount'].' '.$wire['currency'],lang('Assistant.'.$query['method']),
            lang('Assistant.'.$account),lang('Assistant.due').' '.Language::amount($due-$query['cents']).' '.$wire['currency']]).$notice,
            'confirm'=>true,'path'=>base_url('finance/'.$id)];
    }
}
