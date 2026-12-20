<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>@yield('title', 'Seller dashboard') · SabayTinh</title>
    <style>
        :root{font-family:Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;color:#221a2e;background:#f6f4fa}*{box-sizing:border-box}body{margin:0}a{color:inherit;text-decoration:none}button,input,select,textarea{font:inherit}.shell{min-height:100vh;display:flex}.side{width:230px;background:#21142d;color:#eee8f5;padding:28px 18px;display:flex;flex-direction:column;gap:28px}.brand{font-size:20px;font-weight:800;padding:0 12px}.brand span{color:#a65bff}.nav{display:grid;gap:7px}.nav a{padding:12px;border-radius:11px;color:#c3b6d1}.nav a.active,.nav a:hover{background:#382548;color:white}.main{flex:1;min-width:0}.top{height:76px;background:#fff;border-bottom:1px solid #eee9f2;display:flex;align-items:center;justify-content:space-between;padding:0 30px}.content{max-width:1150px;margin:auto;padding:30px}.heading{display:flex;justify-content:space-between;align-items:flex-end;margin-bottom:20px}.heading h1{margin:0;font-size:27px}.muted{color:#81788d}.grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}.card,.panel{background:white;border:1px solid #ece7f1;border-radius:16px;padding:18px;box-shadow:0 5px 20px #28143a08}.stat small{color:#81788d}.stat strong{display:block;font-size:25px;margin-top:8px}.panel{margin-top:16px}.panel h2{font-size:17px;margin:0 0 14px}.table-wrap{overflow:auto}table{border-collapse:collapse;width:100%;white-space:nowrap}th,td{text-align:left;padding:12px 10px;border-bottom:1px solid #f0edf3;font-size:13px}th{font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#857b91}.field{border:1px solid #e5dfea;border-radius:9px;padding:9px;background:#fff;color:#281e32;min-width:100px}.btn{display:inline-flex;align-items:center;justify-content:center;border:0;border-radius:9px;padding:9px 13px;background:#8737f4;color:white;font-weight:700;cursor:pointer}.btn.secondary{background:#f2edf8;color:#3c2d4c}.btn.danger{background:#fff0f0;color:#bd2929}.badge{display:inline-block;border-radius:999px;padding:5px 9px;background:#f0e8fa;color:#7430c4;text-transform:capitalize;font-size:11px;font-weight:700}.badge.pending{background:#fff3d8;color:#986500}.badge.delivered{background:#e1f6eb;color:#16854b}.notice{padding:11px 14px;border-radius:10px;background:#e7f8ee;color:#167c47;margin-bottom:14px}.error{color:#bd2929;font-size:13px}.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.form-grid label{display:grid;gap:5px;font-size:12px;color:#6f6579}.pagination{padding:14px 0}.pagination nav{display:flex;justify-content:space-between}.pagination a,.pagination span{padding:7px 10px;background:white;border-radius:8px;margin-right:4px}@media(max-width:820px){.side{width:68px;padding:20px 8px}.brand{font-size:0}.brand span{font-size:18px}.nav a{font-size:0;text-align:center}.nav a:before{content:attr(data-icon);font-size:18px}.content{padding:18px}.grid{grid-template-columns:repeat(2,1fr)}}@media(max-width:540px){.side{width:56px}.top{padding:0 14px}.content{padding:14px}.grid{gap:8px}.card,.panel{padding:13px}.form-grid{grid-template-columns:1fr}}

        .pagination svg{width:16px;height:16px;max-width:16px;vertical-align:middle}.pagination nav{align-items:center;gap:8px}.pagination nav svg{width:16px;height:16px}
        .orders-table{min-width:1080px}.orders-table th,.orders-table td{white-space:normal;vertical-align:top}.order-actions{display:flex;gap:6px;flex-wrap:wrap}.order-actions form{margin:0}
        .product-cell{display:flex;align-items:center;gap:12px;min-width:260px;white-space:normal}.product-thumb,.product-placeholder{width:58px;height:58px;flex:0 0 58px;object-fit:cover;border-radius:12px;background:#f2edf8}.product-placeholder{display:grid;place-items:center;color:#7e35cf;font-size:22px}.product-description{display:block;max-width:360px;margin-top:4px}
    </style>
</head>
<body>
<div class="shell">
    <aside class="side">
        <a class="brand" href="{{ route('seller.dashboard') }}">SabayTinh<span> Seller</span></a>
        <nav class="nav">
            <a data-icon="▦" class="{{ request()->routeIs('seller.dashboard') ? 'active' : '' }}" href="{{ route('seller.dashboard') }}">Overview</a>
            <a data-icon="□" class="{{ request()->routeIs('seller.products.*') ? 'active' : '' }}" href="{{ route('seller.products.index') }}">Products &amp; inventory</a>
            <a data-icon="▤" class="{{ request()->routeIs('seller.orders.*') ? 'active' : '' }}" href="{{ route('seller.orders.index') }}">Orders</a>
            <a data-icon="$" class="{{ request()->routeIs('seller.earnings.*') ? 'active' : '' }}" href="{{ route('seller.earnings.index') }}">Earnings &amp; transactions</a>
            <a data-icon="⇧" class="{{ request()->routeIs('seller.payouts.*') ? 'active' : '' }}" href="{{ route('seller.payouts.index') }}">Payouts</a>
        </nav>
    </aside>
    <main class="main">
        <header class="top"><strong>{{ auth()->user()->store->name }}</strong><form method="post" action="{{ route('seller.logout') }}">@csrf<button class="btn secondary" type="submit">Sign out</button></form></header>
        <div class="content">
            @if(session('success'))<div class="notice">{{ session('success') }}</div>@endif
            @if($errors->any())<div class="notice" style="background:#fff0f0;color:#a52b35">{{ $errors->first() }}</div>@endif
            @yield('content')
        </div>
    </main>
</div>
</body>
</html>
