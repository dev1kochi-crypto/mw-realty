@extends('cms-kit::layouts.cms')

@section('breadcrumbs')
    <li class="breadcrumb-item"><a href="{{ url('/crm/website-leads/spam') }}">Website Leads › Spam</a></li>
    <li class="breadcrumb-item active" aria-current="page">Spam settings</li>
@endsection

@section('content')
<form method="POST" action="{{ route('cms.spam-enquiries.settings.update') }}">
    @csrf
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3">
            <h6 class="mb-0 fw-bold text-primary">Spam settings</h6>
            <small class="text-muted">One entry per line. These lists only add warning points — a form is held when the points add up, and nothing is ever deleted without you seeing it in the CRM (Website Leads › Needs review / Spam).</small>
        </div>
        <div class="card-body p-4">
            <div class="row g-4">
                <div class="col-md-6">
                    <label class="form-label fw-semibold" for="keyword">Blocked words</label>
                    <textarea id="keyword" name="keyword" rows="10" class="form-control" placeholder="casino&#10;crypto investment&#10;seo services">{{ old('keyword', $lists['keyword']) }}</textarea>
                    <div class="form-text">A message containing any of these words or phrases gets strong spam points. Don't add normal property words.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold" for="email_domain">Throwaway email domains</label>
                    <textarea id="email_domain" name="email_domain" rows="10" class="form-control" placeholder="mailinator.com&#10;10minutemail.com&#10;guerrillamail.com">{{ old('email_domain', $lists['email_domain']) }}</textarea>
                    <div class="form-text">Temporary email services people use to hide. Just the domain, e.g. <code>mailinator.com</code>.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold" for="blocked_sender">Blocked senders</label>
                    <textarea id="blocked_sender" name="blocked_sender" rows="8" class="form-control" placeholder="spammer@example.com&#10;971501234567">{{ old('blocked_sender', $lists['blocked_sender']) }}</textarea>
                    <div class="form-text">Emails or phone numbers (digits only). Forms from them go straight to Spam. Filled in by the <i class="fas fa-ban"></i> Block button in the CRM too.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold" for="trusted_sender">Trusted senders</label>
                    <textarea id="trusted_sender" name="trusted_sender" rows="8" class="form-control">{{ old('trusted_sender', $lists['trusted_sender']) }}</textarea>
                    <div class="form-text">Never held (unless they fill the hidden bot trap). Filled in automatically when you press <strong>Not spam</strong>.</div>
                </div>
            </div>
        </div>
        <div class="card-footer bg-white d-flex justify-content-end gap-2 py-3">
            <a href="{{ url('/crm/website-leads/spam') }}" class="btn btn-outline-secondary">Back to held forms (CRM)</a>
            <button class="btn btn-primary">Save settings</button>
        </div>
    </div>
</form>
@endsection
