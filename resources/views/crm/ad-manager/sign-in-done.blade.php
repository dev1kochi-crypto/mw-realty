<!doctype html>
{{-- End of an ad platform sign-in (Crm\Ads\AdsController::signInDone), shown in the popup Connect opened:
     hand the result's CRM path to the Ads screen that opened it, then close. If the tab stays open
     (opened directly) continue to that path here. --}}
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ad account sign-in</title>
    <style>body { font-family: system-ui, sans-serif; display: grid; place-items: center; min-height: 100vh; margin: 0; color: #444; text-align: center; }</style>
</head>
<body>
    <p>Done — returning to the CRM…<br><a href="{{ $url }}">Continue</a></p>
    <script>
        (function () {
            var path = @json($path);
            var url = @json($url);
            var signIn = @json($signIn);
            // The CRM tab that started the sign-in listens on this channel (works even when the platform cut window.opener).
            if ('BroadcastChannel' in window) {
                new BroadcastChannel('crm-ads-connect').postMessage({ path: path, signIn: signIn });
            } else {
                try { if (window.opener && !window.opener.closed) window.opener.location.href = url; } catch (e) {}
            }
            window.close(); // only closes a tab the CRM opened
            // Still open (the browser kept the tab): continue here instead.
            setTimeout(function () { window.location.replace(url); }, 400);
        })();
    </script>
</body>
</html>
