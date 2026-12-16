{{-- One country's fields (add form + edit modal). $v = old input to refill, $prefix keeps ids unique. --}}
<div class="row g-3">
    <div class="col-4">
        <label class="form-label small fw-bold text-muted text-uppercase" for="{{ $prefix }}_code">Code <span class="text-danger">*</span></label>
        <input type="text" id="{{ $prefix }}_code" name="code" maxlength="2" class="form-control text-uppercase" placeholder="IN" value="{{ $v['code'] ?? '' }}" required>
    </div>
    <div class="col-8">
        <label class="form-label small fw-bold text-muted text-uppercase" for="{{ $prefix }}_name">Country name <span class="text-danger">*</span></label>
        <input type="text" id="{{ $prefix }}_name" name="name" maxlength="80" class="form-control" placeholder="India" value="{{ $v['name'] ?? '' }}" required>
    </div>
    <div class="col-4">
        <label class="form-label small fw-bold text-muted text-uppercase" for="{{ $prefix }}_flag">Flag</label>
        <input type="text" id="{{ $prefix }}_flag" name="flag" maxlength="16" class="form-control" placeholder="🇮🇳" value="{{ $v['flag'] ?? '' }}">
    </div>
    <div class="col-8">
        <label class="form-label small fw-bold text-muted text-uppercase" for="{{ $prefix }}_currency">Prices in (currency) <span class="text-danger">*</span></label>
        <input type="text" id="{{ $prefix }}_currency" name="currency" maxlength="3" class="form-control text-uppercase" placeholder="INR" value="{{ $v['currency'] ?? '' }}" required>
    </div>
    <div class="col-12">
        <label class="form-label small fw-bold text-muted text-uppercase d-block">Listings come from</label>
        <div class="form-check form-check-inline">
            <input class="form-check-input" type="radio" name="source" id="{{ $prefix }}_src_local" value="local" @checked(($v['source'] ?? 'local') === 'local')>
            <label class="form-check-label" for="{{ $prefix }}_src_local">This database</label>
        </div>
        <div class="form-check form-check-inline">
            <input class="form-check-input" type="radio" name="source" id="{{ $prefix }}_src_remote" value="remote" @checked(($v['source'] ?? '') === 'remote')>
            <label class="form-check-label" for="{{ $prefix }}_src_remote">Another website</label>
        </div>
    </div>
    <div class="col-12 xb-remote">
        <label class="form-label small fw-bold text-muted text-uppercase" for="{{ $prefix }}_base_url">Website address</label>
        <input type="url" id="{{ $prefix }}_base_url" name="base_url" maxlength="255" class="form-control" placeholder="https://in.example.com" value="{{ $v['base_url'] ?? '' }}">
    </div>
    <div class="col-12 xb-remote">
        <label class="form-label small fw-bold text-muted text-uppercase" for="{{ $prefix }}_api_key">Feed key</label>
        <input type="password" id="{{ $prefix }}_api_key" name="api_key" maxlength="255" class="form-control" autocomplete="new-password" placeholder="The CROSS_BORDER_FEED_KEY set on that website">
    </div>
</div>
