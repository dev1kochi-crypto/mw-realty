<script setup>
// Spam trap: a text field people never see (off-screen, skipped by Tab and autofill). Bots that fill
// every field fill this one too; the form guard in bootstrap.js then flags the submission, and the
// server's spam checks (App\Services\Spam\SpamGuard) hold it in Spam Enquiries.
</script>

<template>
    <div class="mw-hp-wrap" aria-hidden="true">
        <label>Leave this empty <input class="mw-hp" type="text" name="mw_confirm_site" value="" tabindex="-1" autocomplete="off"></label>
    </div>
</template>

<style>
.mw-hp-wrap { position: absolute !important; left: -10000px !important; top: auto !important; width: 1px !important; height: 1px !important; overflow: hidden !important; }
</style>
