<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\JobFlyer;
use App\Models\Language;
use App\Models\WhatsappContact;
use App\Rules\DeliverableContactEmail;
use App\Services\ContactFormProtectionService;
use App\Services\ResumeForwardService;
use App\Services\StoreControlService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ContactController extends Controller
{
    public function showForm(StoreControlService $storeControls)
    {
        $locale = session('locale', config('app.locale'));

        App::setLocale($locale);

        $lang = Cache::remember('contact_languages', now()->addHours(24), fn () => Language::all());
        $flyers = Cache::remember('contact_active_job_flyers', now()->addMinutes(10), fn () => JobFlyer::active()->orderBy('sort_order')->get()
        );
        $directoryContacts = WhatsappContact::query()
            ->where('active', true)
            ->where('show_on_contact_page', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $isOtica = $storeControls->isOtica();
        $contactGuideEnabled = $storeControls->navigationVisible('header', 'guide')
            || $storeControls->navigationVisible('footer', 'guide');

        return view('contact.form', compact('lang', 'locale', 'flyers', 'directoryContacts', 'isOtica', 'contactGuideEnabled'));
    }

    public function store(
        Request $request,
        StoreControlService $storeControls,
        ResumeForwardService $resumes,
        ContactFormProtectionService $protection
    ) {
        $isOtica = $storeControls->isOtica();
        $type = $isOtica ? 4 : (int) $request->input('contact_type');
        $request->merge([
            'contact_type' => $type,
            'name' => trim((string) $request->input('name')),
            'email' => mb_strtolower(trim((string) $request->input('email'))),
            'phone' => trim((string) $request->input('phone')),
            'message' => trim((string) $request->input('message')),
        ]);

        if ($protectionError = $protection->validationError($request, 'contact')) {
            return back()
                ->withErrors(['contact' => $protectionError])
                ->withInput($request->except(['attachment', 'company_website']));
        }

        $rules = [
            'name' => ['required', 'string', 'min:2', 'max:100', 'regex:/^[^<>\r\n]+$/u'],
            'contact_type' => ['required', $isOtica ? 'in:4' : 'in:1,2'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', new DeliverableContactEmail],
            'phone' => ['nullable', 'string', 'max:25', 'regex:/^[0-9\s()+\-]*$/'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
            'store_name' => $type === 2
                ? ['required', Rule::in(array_values(Contact::STORES))]
                : ['nullable', 'string', 'max:255'],
            'attachment' => match ($type) {
                2 => 'required|file|mimes:pdf,jpg,jpeg,png|max:2048',
                4 => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
                default => 'nullable',
            },
        ];

        $validator = Validator::make($request->all(), $rules);
        $validator->after(function ($validator) use ($request, $protection) {
            if ($reason = $protection->suspiciousContentReason(
                (string) $request->input('name'),
                (string) $request->input('message')
            )) {
                $validator->errors()->add('message', $reason);
            }
        });

        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput($request->except(['attachment', 'company_website']));
        }

        $validated = $validator->validated();
        $reservation = $protection->reserveSubmission($validated['email'], $validated['message'], $type);
        if (! $reservation) {
            return back()->withErrors(['contact' => 'Esta mensagem já foi recebida. Aguarde antes de enviá-la novamente.']);
        }

        $storedAttachment = null;

        try {
            if ($request->hasFile('attachment')) {
                $storedAttachment = $request->file('attachment')
                    ->store('attachments', 'public');
                $validated['attachment'] = $storedAttachment;
            }

            $contact = Contact::create($validated);
        } catch (\Throwable $exception) {
            $protection->releaseReservation($reservation);
            if ($storedAttachment) {
                Storage::disk('public')->delete($storedAttachment);
            }
            Log::error('Não foi possível salvar o formulário de contato.', [
                'type' => $type,
                'message' => $exception->getMessage(),
            ]);

            return back()->withErrors(['contact' => 'Não foi possível enviar agora. Tente novamente em instantes.']);
        }

        if ($type === 2) {
            try {
                $resumes->queue($contact);
            } catch (\Throwable $exception) {
                Log::error('Não foi possível colocar o currículo na fila de envio.', [
                    'contact_id' => $contact->id,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        $protection->consume($request);

        $successMsg = __('messages.mensagem_sucesso') ?? 'Mensagem enviada com sucesso!';

        return redirect()->back()->with('success', $successMsg);
    }
}
