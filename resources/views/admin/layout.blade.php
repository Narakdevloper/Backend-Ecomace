<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>@yield('title', 'Admin') · SabayTinh</title>
    <style>
        :root{font-family:Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;color:#221a2e;background:#f6f4fa;font-synthesis:none}*{box-sizing:border-box}body{margin:0}a{color:inherit;text-decoration:none}button,input,select,textarea{font:inherit}.shell{min-height:100vh;display:flex}.side{width:248px;background:#21142d;color:#eee8f5;padding:28px 18px;display:flex;flex-direction:column;gap:30px}.brand{font-size:20px;font-weight:800;letter-spacing:-.4px;padding:0 12px}.brand span{color:#a65bff}.nav{display:grid;gap:7px}.nav a{padding:12px;border-radius:11px;color:#c3b6d1}.nav a.active,.nav a:hover{background:#382548;color:white}.side-foot{margin-top:auto;color:#aa9bb6;font-size:13px}.main{flex:1;min-width:0}.top{height:76px;background:white;border-bottom:1px solid #eee9f2;display:flex;align-items:center;justify-content:space-between;padding:0 34px}.top strong{font-size:14px}.content{max-width:1200px;margin:auto;padding:34px}.heading{display:flex;align-items:flex-end;justify-content:space-between;margin-bottom:24px}.heading h1{margin:0;font-size:28px;letter-spacing:-.7px}.muted{color:#81788d}.grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}.card,.panel{background:white;border:1px solid #ece7f1;border-radius:16px;padding:20px;box-shadow:0 5px 20px #28143a08}.stat small{color:#81788d}.stat strong{display:block;font-size:27px;margin-top:10px}.panel{margin-top:18px}.panel h2{font-size:17px;margin:0 0 16px}.table-wrap{overflow:auto}table{border-collapse:collapse;width:100%;white-space:nowrap}th,td{text-align:left;padding:14px 12px;border-bottom:1px solid #f0edf3;font-size:14px}th{font-size:12px;text-transform:uppercase;letter-spacing:.06em;color:#857b91}tbody tr:last-child td{border-bottom:0}.badge{display:inline-block;border-radius:999px;padding:6px 10px;background:#f0e8fa;color:#7430c4;text-transform:capitalize;font-size:12px;font-weight:700}.badge.pending{background:#fff3d8;color:#986500}.badge.cancelled{background:#ffebeb;color:#c33232}.badge.delivered{background:#e1f6eb;color:#16854b}.btn{display:inline-flex;align-items:center;justify-content:center;border:0;border-radius:10px;padding:11px 15px;background:#8737f4;color:white;font-weight:700;cursor:pointer}.btn.secondary{background:#f2edf8;color:#3c2d4c}.btn.danger{background:#fff0f0;color:#bd2929}.btn:disabled{opacity:.45;cursor:not-allowed}.filters{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px}.field{border:1px solid #e5dfea;border-radius:10px;padding:11px 12px;background:#fff;color:#281e32;min-width:150px}.notice{padding:12px 15px;border-radius:10px;background:#e7f8ee;color:#167c47;margin-bottom:16px}.error{color:#bd2929;font-size:13px}.split{display:grid;grid-template-columns:1.4fr 1fr;gap:18px}.kv{display:grid;grid-template-columns:140px 1fr;gap:12px;padding:10px 0;border-bottom:1px solid #f1edf4;font-size:14px}.actions{display:flex;gap:8px;flex-wrap:wrap}.timeline{border-left:2px solid #ede5f4;padding-left:18px;margin-left:7px}.event{position:relative;margin:16px 0}.event:before{content:"";position:absolute;left:-24px;top:5px;width:10px;height:10px;border-radius:50%;background:#8a3df1}.login-wrap{min-height:100vh;display:grid;place-items:center;padding:24px;background:radial-gradient(at 10% 0%,#efe4ff,#f8f6fb 52%)}.login{width:min(420px,100%);background:#fff;padding:34px;border-radius:20px;box-shadow:0 20px 60px #29153b1a}.login h1{margin:0 0 6px}.login form{display:grid;gap:12px;margin-top:24px}.login label{font-size:13px;font-weight:700}.login input{display:block;width:100%;margin-top:6px}.pagination{padding:16px 0}.pagination nav{display:flex;justify-content:space-between}.pagination a,.pagination span{padding:7px 10px;border-radius:8px;background:white;margin-right:4px}.pagination svg{width:16px;height:16px;max-width:16px;vertical-align:middle}.pagination nav{align-items:center;gap:8px}.pagination nav svg{width:16px;height:16px}
        .pagination svg{width:16px;height:16px;max-width:16px;vertical-align:middle}.pagination nav{align-items:center;gap:8px}.pagination nav svg{width:16px;height:16px}.product-cell{display:flex;align-items:center;gap:10px;min-width:220px}.product-thumb,.product-placeholder{width:56px;height:56px;flex:0 0 56px;object-fit:cover;border-radius:10px;background:#f2edf8}.product-placeholder{display:grid;place-items:center;color:#7e35cf;font-size:22px}
        @media(max-width:850px){.side{width:76px;padding:20px 10px}.brand{font-size:0}.brand span{font-size:20px}.nav a{font-size:0;text-align:center}.nav a:before{content:attr(data-icon);font-size:18px}.content{padding:22px}.grid{grid-template-columns:repeat(2,1fr)}.split{grid-template-columns:1fr}}
        @media(max-width:540px){.side{width:58px}.top{padding:0 16px}.content{padding:16px}.grid{gap:9px}.card,.panel{padding:14px}.heading h1{font-size:23px}.kv{grid-template-columns:110px 1fr}}
    </style>
</head>
<body>
<div class="shell">
    <aside class="side">
        <a class="brand" href="{{ route('admin.dashboard') }}">SabayTinh<span> Admin</span></a>
        <nav class="nav">
            <a data-icon="▦" class="{{ request()->routeIs('admin.dashboard') ? 'active' : '' }}" href="{{ route('admin.dashboard') }}">Dashboard</a>
            <a data-icon="▤" class="{{ request()->routeIs('admin.orders.*') ? 'active' : '' }}" href="{{ route('admin.orders.index') }}">Orders</a>
            <a data-icon="□" class="{{ request()->routeIs('admin.products.*') ? 'active' : '' }}" href="{{ route('admin.products.index') }}">Products &amp; stock</a>
            <a data-icon="◈" class="{{ request()->routeIs('admin.categories.*') ? 'active' : '' }}" href="{{ route('admin.categories.index') }}">Categories</a>
            <a data-icon="♙" class="{{ request()->routeIs('admin.customers.*') ? 'active' : '' }}" href="{{ route('admin.customers.index') }}">Customers</a>
            <a data-icon="✦" class="{{ request()->routeIs('admin.promotions.*') ? 'active' : '' }}" href="{{ route('admin.promotions.index') }}">Promotions</a>
            <a data-icon="♧" class="{{ request()->routeIs('admin.seller-applications.*') ? 'active' : '' }}" href="{{ route('admin.seller-applications.index') }}">Seller applications</a>
            <a data-icon="$" class="{{ request()->routeIs('admin.sellers.*') ? 'active' : '' }}" href="{{ route('admin.sellers.index') }}">Sellers &amp; commission</a>
            <a data-icon="▣" class="{{ request()->routeIs('admin.finance.*', 'admin.cod-collections.*', 'admin.payouts.*') ? 'active' : '' }}" href="{{ route('admin.finance.index') }}">Payments &amp; finance</a>
        </nav>
        <div class="side-foot">Signed in as<br><strong>{{ auth()->user()->name }}</strong></div>
    </aside>
    <main class="main">
        <header class="top"><strong>@yield('eyebrow', 'STORE MANAGEMENT')</strong><form method="post" action="{{ route('admin.logout') }}">@csrf<button class="btn secondary" type="submit">Sign out</button></form></header>
        <div class="content">
            @if(session('success'))<div class="notice">{{ session('success') }}</div>@endif
            @yield('content')
        </div>
    </main>
</div>
</body>
</html>
