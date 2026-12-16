@extends('cms-kit::layouts.cms')

@section('breadcrumbs')
    <li class="breadcrumb-item active" aria-current="page">Cross-border Countries</li>
@endsection

@section('content')

@if(session('error'))
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        {{ session('error') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
@endif

<div class="row g-4">
    @if($cmsUser->can('cross-border.create'))
    <div class="col-xl-4">
        <div class="card glass-card h-100">
            <div class="card-body">
                @if ($errors->any() && !old('_edit_id'))
                    <div class="alert alert-danger"><ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
                @endif
                <div class="d-flex align-items-center mb-4">
                    <div class="avatar-sm bg-primary text-white rounded-circle d-flex align-items-center justify-content-center me-2" style="width: 32px; height: 32px;">
                        <i class="fas fa-plus ps-0" style="font-size: 0.8rem;"></i>
                    </div>
                    <h5 class="fw-bold mb-0">Add a Country</h5>
                </div>
                <div class="alert alert-light border-start border-primary border-4 py-2 px-3 mb-4 small text-muted lh-sm">
                    <p class="mb-2">Visitors pick these countries on the website's <a href="{{ url('/cross-border-compare') }}" target="_blank">cross-border comparison</a> page, search their listings and compare them side by side.</p>
                    <p class="mb-2"><strong>This database</strong> — the country's listings are in this system (listings with that country set).</p>
                    <p class="mb-0"><strong>Another website</strong> — the country has its own website (own domain and data) running this same system. Enter its address and the <em>feed key</em> set on that website (<code>CROSS_BORDER_FEED_KEY</code> in its .env).</p>
                </div>
                <form action="{{ route('cms.cross-border.store') }}" method="POST" class="xb-form">
                    @csrf
                    @include('cms-kit::cross-border.fields', ['prefix' => 'new', 'v' => old('_edit_id') ? [] : old()])
                    <button type="submit" class="btn btn-primary btn-premium w-100 py-3 shadow-sm mt-2">
                        <i class="fas fa-save me-2"></i> Save Country
                    </button>
                </form>
            </div>
        </div>
    </div>
    @endif

    <div class="{{ $cmsUser->can('cross-border.create') ? 'col-xl-8' : 'col-12' }}">
        <div class="card glass-card h-100">
            <div class="card-body p-4">
                <div class="p-4 border-bottom">
                    <h5 class="fw-bold mb-0">Countries</h5>
                    <small class="text-muted">Shown on the comparison page in this order. <strong>Test</strong> checks the listings can be read.</small>
                </div>
                <div class="alert {{ $feedOn ? 'alert-success' : 'alert-light border' }} small mt-3 mb-0">
                    <i class="fas fa-rss me-1"></i>
                    @if($feedOn)
                        This website's own feed is <strong>on</strong> — other country websites can read its listings with the feed key (<code>CROSS_BORDER_FEED_KEY</code>).
                    @else
                        This website's own feed is <strong>off</strong>. To let other country websites read its listings, set <code>CROSS_BORDER_FEED_KEY</code> in this site's .env and give them the same key.
                    @endif
                </div>
                <div class="table-responsive pt-3">
                    <table class="table premium-table mb-0 align-middle">
                        <thead>
                            <tr>
                                <th class="ps-4">Country</th>
                                <th>Currency</th>
                                <th>Listings from</th>
                                <th class="text-center">Status</th>
                                <th class="text-end pe-4">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        @forelse($countries as $country)
                            <tr>
                                <td class="ps-4">
                                    <span class="me-1" style="font-size:1.2rem">{{ $country->flag }}</span>
                                    <strong>{{ $country->name }}</strong> <code class="text-muted">{{ $country->code }}</code>
                                    @if($country->isHome())<span class="badge bg-light text-dark border ms-1">This website</span>@endif
                                </td>
                                <td><code>{{ $country->currency }}</code></td>
                                <td class="small">
                                    @if($country->isRemote())
                                        <i class="fas fa-globe me-1 text-primary"></i>{{ $country->base_url }}
                                    @else
                                        <i class="fas fa-database me-1 text-muted"></i>This database
                                    @endif
                                </td>
                                <td class="text-center">
                                    @if($cmsUser->can('cross-border.edit'))
                                        <form action="{{ route('cms.cross-border.toggle-status', $country->id) }}" method="POST" class="d-inline">
                                            @csrf
                                            <button type="submit" class="badge border-0 {{ $country->status ? 'bg-success' : 'bg-secondary' }}" title="Click to {{ $country->status ? 'hide' : 'show' }}">{{ $country->status ? 'Shown' : 'Hidden' }}</button>
                                        </form>
                                    @else
                                        <span class="badge {{ $country->status ? 'bg-success' : 'bg-secondary' }}">{{ $country->status ? 'Shown' : 'Hidden' }}</span>
                                    @endif
                                </td>
                                <td class="text-end pe-4 text-nowrap">
                                    @if($cmsUser->can('cross-border.edit'))
                                        <form action="{{ route('cms.cross-border.test', $country->id) }}" method="POST" class="d-inline">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-light" title="Test"><i class="fas fa-plug me-1"></i>Test</button>
                                        </form>
                                        <button type="button" class="btn btn-sm btn-light edit-country" title="Edit"
                                            data-id="{{ $country->id }}" data-code="{{ $country->code }}" data-name="{{ $country->name }}" data-flag="{{ $country->flag }}"
                                            data-currency="{{ $country->currency }}" data-source="{{ $country->source }}" data-base_url="{{ $country->base_url }}" data-has_key="{{ $country->api_key ? 1 : 0 }}">
                                            <i class="fas fa-pen"></i>
                                        </button>
                                    @endif
                                    @if($cmsUser->can('cross-border.delete') && !$country->isHome())
                                        <form action="{{ route('cms.cross-border.destroy', $country->id) }}" method="POST" class="d-inline" onsubmit="return confirm('Delete {{ $country->name }}?');">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-light text-danger" title="Delete"><i class="fas fa-trash"></i></button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted py-4">No countries yet.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

@if($cmsUser->can('cross-border.edit'))
<div class="modal fade" id="editCountryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content xb-form" id="editCountryForm">
            @csrf
            @method('PUT')
            <input type="hidden" name="_edit_id" id="edit_id" value="{{ old('_edit_id') }}">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">Edit Country</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                @if ($errors->any() && old('_edit_id'))
                    <div class="alert alert-danger"><ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
                @endif
                @include('cms-kit::cross-border.fields', ['prefix' => 'edit', 'v' => old('_edit_id') ? old() : []])
                <small class="text-muted" id="edit_key_note" style="display:none;">A feed key is saved — leave the key empty to keep it.</small>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save me-1"></i> Update</button>
            </div>
        </form>
    </div>
</div>
@endif

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', function () {
        // "Another website" shows the address + key fields.
        function syncSource(form) {
            var remote = form.querySelector('[name="source"]:checked')?.value === 'remote';
            form.querySelectorAll('.xb-remote').forEach(function (el) { el.style.display = remote ? '' : 'none'; });
        }
        document.querySelectorAll('.xb-form').forEach(function (form) {
            form.querySelectorAll('[name="source"]').forEach(function (r) { r.addEventListener('change', function () { syncSource(form); }); });
            syncSource(form);
        });

        var modalEl = document.getElementById('editCountryModal');
        if (!modalEl) return;
        var modal = new bootstrap.Modal(modalEl);
        var form = document.getElementById('editCountryForm');
        var updateUrl = @json(route('cms.cross-border.update', '__ID__'));

        function open(d) {
            form.action = updateUrl.replace('__ID__', d.id);
            document.getElementById('edit_id').value = d.id;
            ['code', 'name', 'flag', 'currency', 'base_url'].forEach(function (k) { form.querySelector('[name="' + k + '"]').value = d[k] || ''; });
            form.querySelector('[name="api_key"]').value = '';
            var src = form.querySelector('[name="source"][value="' + (d.source || 'local') + '"]');
            if (src) src.checked = true;
            document.getElementById('edit_key_note').style.display = String(d.has_key) === '1' ? '' : 'none';
            syncSource(form);
            modal.show();
        }
        document.querySelectorAll('.edit-country').forEach(function (btn) {
            btn.addEventListener('click', function () { open(btn.dataset); });
        });
        @if ($errors->any() && old('_edit_id'))
            open({ id: @json(old('_edit_id')), code: @json(old('code')), name: @json(old('name')), flag: @json(old('flag')), currency: @json(old('currency')), source: @json(old('source')), base_url: @json(old('base_url')), has_key: 0 });
        @endif
    });
</script>
@endpush
@endsection
