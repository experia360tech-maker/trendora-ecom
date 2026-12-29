<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Homepage preview · {{ config('app.name') }}</title>
<style>body{margin:32px auto;padding:0 16px;max-width:1180px;background:#f4f6f6;color:#153738;font:16px system-ui}p{padding:36px;background:white;border-radius:16px;text-align:center}</style>
</head>
<body>
<main>
<h1>Homepage preview</h1>
<p id="empty">Loading banners…</p>
<marketplace-banners preview store="{{ config('frontend.website') }}"></marketplace-banners>
</main>
<script>
const banners=document.querySelector('marketplace-banners'), empty=document.getElementById('empty');
banners.addEventListener('banner-count', e=>{empty.hidden=!!e.detail; empty.textContent='No banners are live right now.'});
banners.addEventListener('banner-error', ()=>{empty.textContent='Could not load banners. Please try again.'});
</script>
<script src="/marketplace-banners.js"></script>
</body>
</html>
