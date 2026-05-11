<?php
require_once 'config.php';
require_once 'functions.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php"); exit;
}

$user_id = $_SESSION['user_id'];

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$user_id]);
$user = $stmt->fetch();
if (!$user) { session_destroy(); header("Location: login.php"); exit; }

$hasActiveBooking = hasActiveCheckIn($pdo, $user_id);
$activeBooking    = $hasActiveBooking ? getActiveBooking($pdo, $user_id) : null;

$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$user_id]);
$unreadCount = (int)$unreadStmt->fetchColumn();

$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$user_id]);
$notificationCount = (int)$notifStmt->fetchColumn();

$hour     = (int)date('H');
$greeting = $hour < 12 ? 'Good Morning' : ($hour < 17 ? 'Good Afternoon' : 'Good Evening');

// ── Food data ─────────────────────────────────────────────────────
$filipinoFoods = [
    ['name'=>'Chicken Adobo','description'=>'The unofficial national dish of the Philippines. Chicken marinated in vinegar, soy sauce, garlic, and bay leaves, then simmered to perfection.','price'=>250,'image'=>'pics/food1.png','category'=>'Filipino','origin'=>'Luzon','spiciness'=>'Mild','featured'=>true],
    ['name'=>'Pork Sinigang','description'=>'A sour soup made with tamarind, pork belly, and various vegetables. Comforting and flavorful.','price'=>280,'image'=>'pics/food2.png','category'=>'Filipino','origin'=>'Tagalog Region','spiciness'=>'Mild','featured'=>true],
    ['name'=>'Lechon','description'=>'Whole roasted pig with crispy skin and tender meat. A centerpiece of Filipino celebrations.','price'=>1500,'price_unit'=>'/kg','image'=>'pics/food3.png','category'=>'Filipino','origin'=>'Cebu','spiciness'=>'Mild','featured'=>true],
    ['name'=>'Sisig','description'=>'Sizzling chopped pig face and ears seasoned with calamansi, chili, and onions. Topped with egg.','price'=>220,'image'=>'pics/food4.png','category'=>'Filipino','origin'=>'Pampanga','spiciness'=>'Spicy','featured'=>true],
    ['name'=>'Kare-Kare','description'=>'Oxtail and tripe in a rich peanut sauce, served with bagoong (shrimp paste) on the side.','price'=>320,'image'=>'pics/food5.png','category'=>'Filipino','origin'=>'Pampanga','spiciness'=>'Mild','featured'=>true],
    ['name'=>'Pancit Canton','description'=>'Stir-fried noodles with vegetables, meat, and seafood. Symbolizes long life at birthdays.','price'=>200,'image'=>'pics/food6.png','category'=>'Filipino','origin'=>'Chinese-Filipino','spiciness'=>'Mild','featured'=>true],
    ['name'=>'Lumpiang Shanghai','description'=>'Crispy spring rolls filled with ground pork, carrots, and onions. Served with sweet and sour sauce.','price'=>180,'image'=>'pics/food7.png','category'=>'Filipino','origin'=>'Chinese-Filipino','spiciness'=>'Mild','featured'=>true],
    ['name'=>'Bulalo','description'=>'A light but savory soup made from beef shank with marrow, corn, and vegetables.','price'=>350,'image'=>'pics/food8.png','category'=>'Filipino','origin'=>'Batangas','spiciness'=>'Mild','featured'=>true],
    ['name'=>'Bicol Express','description'=>'Pork cooked in coconut milk with lots of chili and shrimp paste. Spicy and creamy from Bicol.','price'=>240,'image'=>'pics/food9.png','category'=>'Filipino','origin'=>'Bicol','spiciness'=>'Very Spicy','featured'=>true],
    ['name'=>'Chicken Inasal','description'=>'Grilled chicken marinated in calamansi, ginger, lemongrass, and annatto oil. A Bacolod specialty.','price'=>210,'image'=>'pics/food10.png','category'=>'Filipino','origin'=>'Bacolod','spiciness'=>'Mild','featured'=>true],
];
$americanFoods = [
    ['name'=>'Classic Burger','description'=>'Juicy beef patty with lettuce, tomato, cheese, and our special sauce. Served with crispy fries.','price'=>280,'image'=>'pics/american1.png','category'=>'American','origin'=>'USA','spiciness'=>'Mild','featured'=>true],
    ['name'=>'All-Beef Hotdog','description'=>'Grilled all-beef hotdog in a soft bun with ketchup, mustard, and relish.','price'=>150,'image'=>'pics/american2.png','category'=>'American','origin'=>'USA','spiciness'=>'Mild','featured'=>true],
    ['name'=>'French Fries','description'=>'Crispy golden fries seasoned with sea salt. Served with your choice of dipping sauce.','price'=>120,'image'=>'pics/american3.png','category'=>'American','origin'=>'USA','spiciness'=>'Mild','featured'=>true],
    ['name'=>'Belgian Waffles','description'=>'Light and fluffy waffles topped with powdered sugar, served with maple syrup and butter.','price'=>210,'image'=>'pics/american4.png','category'=>'American','origin'=>'USA','spiciness'=>'Mild','featured'=>true],
    ['name'=>'Buttered Popcorn','description'=>'Freshly popped popcorn with real butter and a touch of salt. Perfect for sharing.','price'=>90,'image'=>'pics/american5.png','category'=>'American','origin'=>'USA','spiciness'=>'Mild','featured'=>false],
    ['name'=>'Loaded Nachos','description'=>'Crispy tortilla chips topped with melted cheese, jalapeños, sour cream, and salsa.','price'=>220,'image'=>'pics/american6.png','category'=>'American','origin'=>'Mexico/USA','spiciness'=>'Spicy','featured'=>true],
];
$swissFoods = [
    ['name'=>'Swiss Fondue','description'=>'Classic melted cheese fondue with Gruyère and Emmental, served with bread cubes.','price'=>550,'image'=>'pics/fon1.jpg','category'=>'Swiss','origin'=>'Switzerland','spiciness'=>'Mild','featured'=>true],
    ['name'=>'Raclette','description'=>'Melted raclette cheese scraped over boiled potatoes, served with pickles and pearl onions.','price'=>480,'image'=>'pics/r1.jpg','category'=>'Swiss','origin'=>'Switzerland','spiciness'=>'Mild','featured'=>true],
    ['name'=>'Rösti','description'=>'Traditional Swiss grated potato pancake fried until golden and crispy.','price'=>220,'image'=>'pics/rt1.jpg','category'=>'Swiss','origin'=>'Switzerland','spiciness'=>'Mild','featured'=>true],
    ['name'=>'Zürcher Geschnetzeltes','description'=>'Sliced veal in a creamy mushroom and white wine sauce, served with Rösti.','price'=>580,'image'=>'pics/z1.jpg','category'=>'Swiss','origin'=>'Zurich','spiciness'=>'Mild','featured'=>true],
    ['name'=>'Älplermagronen','description'=>'Swiss Alpine macaroni with potatoes, cheese, cream, and caramelized onions.','price'=>380,'image'=>'pics/a1.jpg','category'=>'Swiss','origin'=>'Switzerland','spiciness'=>'Mild','featured'=>true],
];
$spanishFoods = [
    ['name'=>'Paella Valenciana','description'=>'Traditional Spanish rice dish with chicken, rabbit, vegetables, and saffron.','price'=>650,'image'=>'pics/p1.jpg','category'=>'Spanish','origin'=>'Valencia','spiciness'=>'Mild','featured'=>true],
    ['name'=>'Tortilla Española','description'=>'Spanish omelette with eggs, potatoes, and onions. Served hot or cold as a tapa.','price'=>200,'image'=>'pics/t1.jpg','category'=>'Spanish','origin'=>'Spain','spiciness'=>'Mild','featured'=>true],
    ['name'=>'Fabada Asturiana','description'=>'Hearty Asturian bean stew with chorizo, morcilla, and pork shoulder.','price'=>420,'image'=>'pics/f1.jpg','category'=>'Spanish','origin'=>'Asturias','spiciness'=>'Mild','featured'=>true],
    ['name'=>'Bacalao a la Vizcaína','description'=>'Salt cod prepared in Basque style with tomatoes, peppers, and onions.','price'=>480,'image'=>'pics/b1.jpg','category'=>'Spanish','origin'=>'Basque Country','spiciness'=>'Mild','featured'=>true],
];
$allFoods = array_merge($filipinoFoods,$americanFoods,$swissFoods,$spanishFoods);

$drinks = [
    ['name'=>'Coca-Cola','description'=>'Classic ice-cold Coca-Cola, the perfect refreshment for any meal.','price'=>60,'image'=>'pics/drink1.png','category'=>'Soft Drinks','size'=>'330ml','featured'=>true],
    ['name'=>'Fresh Lemon Juice','description'=>'Freshly squeezed lemonade with a hint of honey and mint.','price'=>75,'image'=>'pics/drink2.png','category'=>'Fresh Juices','size'=>'350ml','featured'=>true],
    ['name'=>'Sprite','description'=>'Crisp, clean and refreshing lemon-lime soda.','price'=>60,'image'=>'pics/drink3.png','category'=>'Soft Drinks','size'=>'330ml','featured'=>false],
    ['name'=>'Fresh Orange Juice','description'=>'Freshly squeezed orange juice, packed with vitamin C.','price'=>85,'image'=>'pics/drink4.png','category'=>'Fresh Juices','size'=>'350ml','featured'=>true],
    ['name'=>'Mineral Water','description'=>'Pure and refreshing mineral water. Stay hydrated the healthy way.','price'=>40,'image'=>'pics/drink5.png','category'=>'Water','size'=>'500ml','featured'=>false],
    ['name'=>'Fresh Pomelo Juice','description'=>'Unique and refreshing pomelo juice made from fresh Philippine pomelo.','price'=>95,'image'=>'pics/drink6.png','category'=>'Fresh Juices','size'=>'350ml','featured'=>true],
    ['name'=>'Apple Juice','description'=>'Crisp and sweet apple juice, made from fresh apples.','price'=>70,'image'=>'pics/drink7.png','category'=>'Fresh Juices','size'=>'330ml','featured'=>false],
    ['name'=>'Red Horse Beer','description'=>'Strong and bold Filipino beer, served ice-cold.','price'=>95,'image'=>'pics/drink8.png','category'=>'Alcoholic Beverages','size'=>'500ml','alcohol'=>'6.9%','featured'=>true,'age_restricted'=>true],
    ['name'=>'San Miguel Pale Pilsen','description'=>'The classic Filipino beer, light and crisp.','price'=>85,'image'=>'pics/drink9.png','category'=>'Alcoholic Beverages','size'=>'330ml','alcohol'=>'5.0%','featured'=>true,'age_restricted'=>true],
    ['name'=>'Sangria (Red)','description'=>'Traditional Spanish wine punch with red wine, chopped fruit, and brandy.','price'=>220,'image'=>'pics/wine1.jpg','category'=>'Wine Cocktails','size'=>'350ml','alcohol'=>'8-10%','featured'=>true,'age_restricted'=>true],
    ['name'=>'Sangria (White)','description'=>'Refreshing white wine sangria with citrus fruits and peaches.','price'=>220,'image'=>'pics/sg1.jpg','category'=>'Wine Cocktails','size'=>'350ml','alcohol'=>'8-10%','featured'=>true,'age_restricted'=>true],
    ['name'=>'Sangria (Rosé)','description'=>'Elegant rosé wine sangria with strawberries and raspberries.','price'=>240,'image'=>'pics/sg2.jpg','category'=>'Wine Cocktails','size'=>'350ml','alcohol'=>'8-10%','featured'=>true,'age_restricted'=>true],
    ['name'=>'Rosé Lemonade Fizz','description'=>'Crisp rosé wine mixed with fresh lemonade and soda water.','price'=>200,'image'=>'pics/wine2.jpg','category'=>'Wine Cocktails','size'=>'300ml','alcohol'=>'7%','featured'=>true,'age_restricted'=>true],
    ['name'=>'Wine Spritzer (White)','description'=>'Light and refreshing white wine spritzer with soda water.','price'=>180,'image'=>'pics/ws.jpg','category'=>'Wine Cocktails','size'=>'300ml','alcohol'=>'6%','featured'=>true,'age_restricted'=>true],
    ['name'=>'Wine Spritzer (Red)','description'=>'Bold red wine spritzer with soda water and orange slice.','price'=>190,'image'=>'pics/wr.jpg','category'=>'Wine Cocktails','size'=>'300ml','alcohol'=>'6%','featured'=>true,'age_restricted'=>true],
];
$desserts = [
    ['name'=>'Chocolate Cake','description'=>'Rich and moist chocolate cake layered with creamy chocolate frosting.','price'=>180,'image'=>'pics/dessert1.png','category'=>'Cakes','serving'=>'1 slice','featured'=>true],
    ['name'=>'Cheesecake','description'=>'Creamy New York-style cheesecake with a buttery graham crust. Topped with fresh berries.','price'=>190,'image'=>'pics/dessert2.png','category'=>'Cakes','serving'=>'1 slice','featured'=>true],
    ['name'=>'Chocolate Chip Cookies','description'=>'Freshly baked cookies loaded with chocolate chips.','price'=>80,'image'=>'pics/dessert3.png','category'=>'Cookies','serving'=>'3 pieces','featured'=>true],
    ['name'=>'Assorted Pastries','description'=>'A delightful selection of croissants, danishes, and puff pastries.','price'=>150,'image'=>'pics/dessert4.png','category'=>'Pastries & Pies','serving'=>'2 pieces','featured'=>false],
    ['name'=>'Classic Ice Cream','description'=>'Creamy vanilla ice cream made with real vanilla beans.','price'=>90,'image'=>'pics/dessert5.png','category'=>'Ice Cream','serving'=>'1 scoop','featured'=>true],
    ['name'=>'Mango Ice Cream','description'=>'Refreshing mango ice cream made from sweet Philippine mangoes.','price'=>95,'image'=>'pics/dessert6.png','category'=>'Ice Cream','serving'=>'1 scoop','featured'=>true],
    ['name'=>'Greek Yogurt','description'=>'Creamy and tangy Greek yogurt topped with fresh fruits and honey.','price'=>120,'image'=>'pics/dessert7.png','category'=>'Yogurt','serving'=>'1 cup','featured'=>false],
    ['name'=>'Peanut Butter Cookies','description'=>'Soft and chewy peanut butter cookies, sweet and salty.','price'=>85,'image'=>'pics/dessert8.png','category'=>'Cookies','serving'=>'3 pieces','featured'=>true],
];

// Group by category
$foodsByCategory = $drinksByCategory = $dessertsByCategory = [];
foreach ($allFoods as $f)  { $foodsByCategory[$f['category']][]    = $f; }
foreach ($drinks   as $d)  { $drinksByCategory[$d['category']][]   = $d; }
foreach ($desserts as $ds) { $dessertsByCategory[$ds['category']][] = $ds; }

$featuredFoods    = array_filter($allFoods,  fn($x) => $x['featured']);
$featuredDrinks   = array_filter($drinks,    fn($x) => $x['featured']);
$featuredDesserts = array_filter($desserts,  fn($x) => $x['featured']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Foods &amp; Drinks – Bayawan Mini Hotel</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root{
      --primary:#e67e22;--primary-dark:#d35400;--primary-light:#f39c12;
      --secondary:#2c3e50;--secondary-dark:#1a252f;--secondary-light:#34495e;
      --success:#27ae60;--danger:#e74c3c;--warning:#f39c12;--info:#3498db;
    }
    body{
      background:linear-gradient(135deg,rgba(0,0,0,.7),rgba(0,0,0,.5)),
                 url('pics/new.jpg') center/cover no-repeat fixed;
      min-height:100vh; font-family:'Inter',sans-serif; color:#343a40;
    }

    /* ── Navbar ── */
    .navbar{position:relative;z-index:1060;}
    .dropdown-menu{background:rgba(26,37,47,.96);backdrop-filter:blur(10px);border:1px solid rgba(255,255,255,.1);border-radius:16px;padding:.8rem;margin-top:.5rem;z-index:1080!important;}
    .dropdown-item{color:rgba(255,255,255,.85);padding:.7rem 1.2rem;border-radius:12px;transition:all .3s;}
    .dropdown-item:hover{background:rgba(230,126,34,.15);color:#fff;transform:translateX(5px);}
    .dropdown-item i{color:var(--primary);width:1.5rem;}
    .dropdown-divider{border-top:1px solid rgba(255,255,255,.1);}

    /* ── Hero ── */
    .hero{min-height:30vh;display:flex;align-items:center;justify-content:center;text-align:center;color:#fff;position:relative;}
    .hero::before{content:"";position:absolute;inset:0;background:linear-gradient(to bottom,rgba(0,0,0,.3),rgba(0,0,0,.5));pointer-events:none;}
    .hero-content{max-width:800px;padding:2rem;position:relative;z-index:2;}
    .welcome-badge{background:rgba(230,126,34,.2);backdrop-filter:blur(10px);padding:.5rem 1.5rem;border-radius:50px;display:inline-block;margin-bottom:1rem;border:1px solid rgba(255,255,255,.15);font-weight:500;}
    .hero h1{font-size:3rem;font-weight:800;text-shadow:2px 2px 20px rgba(0,0,0,.3);}
    .hero .lead{opacity:.9;font-weight:300;}
    .active-stay-badge{background:rgba(230,126,34,.2);backdrop-filter:blur(10px);padding:.5rem 1.5rem;border-radius:50px;display:inline-block;margin-top:1rem;border:1px solid rgba(255,255,255,.15);color:#fff;}
    .inactive-stay-badge{background:rgba(108,117,125,.2);backdrop-filter:blur(10px);padding:.5rem 1.5rem;border-radius:50px;display:inline-block;margin-top:1rem;border:1px solid rgba(255,255,255,.1);color:rgba(255,255,255,.7);}

    /* ── Quick nav ── */
    .quick-nav{background:rgba(20,30,40,.95)!important;backdrop-filter:blur(10px);border-radius:60px;padding:.6rem;margin:1.5rem auto 2rem;max-width:950px;display:flex;justify-content:center;flex-wrap:wrap;gap:.4rem;border:1px solid rgba(255,255,255,.25);position:sticky;top:10px;z-index:1050;cursor:move;user-select:none;box-shadow:0 10px 30px rgba(0,0,0,.5);}
    .quick-nav-item{color:#fff;padding:.7rem 1.8rem;border-radius:50px;text-decoration:none;font-weight:700;font-size:.95rem;display:inline-flex;align-items:center;gap:8px;transition:all .3s;}
    .quick-nav-item i{color:var(--primary);font-size:1.1rem;}
    .quick-nav-item:hover{background:var(--primary);color:#fff;transform:translateY(-2px);}
    .quick-nav-item:hover i{color:#fff;}

    /* ── Section heading ── */
    .section-heading{color:#fff;font-weight:800;margin-bottom:1.5rem;display:flex;align-items:center;gap:.6rem;}
    .section-heading i{color:var(--primary);}
    .section-title-center{text-align:center;color:#fff;font-weight:800;margin-bottom:.5rem;position:relative;display:inline-block;}
    .section-title-center::after{content:'';position:absolute;bottom:-10px;left:50%;transform:translateX(-50%);width:60px;height:3px;background:linear-gradient(90deg,var(--primary),var(--primary-light));border-radius:2px;}

    /* ── Category tabs ── */
    .category-tabs{background:rgba(255,255,255,.1);backdrop-filter:blur(10px);border-radius:50px;padding:.4rem;display:inline-flex;flex-wrap:wrap;justify-content:center;border:1px solid rgba(255,255,255,.15);margin-bottom:2rem;}
    .category-tab{padding:.5rem 1.4rem;border-radius:50px;color:rgba(255,255,255,.8);cursor:pointer;transition:all .3s;font-size:.88rem;font-weight:600;}
    .category-tab.active{background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff;box-shadow:0 4px 12px rgba(230,126,34,.35);}
    .category-tab:hover:not(.active){background:rgba(255,255,255,.12);}

    /* ── Food cards ── */
    .food-card{background:rgba(26,37,47,.85);backdrop-filter:blur(10px);border:1px solid rgba(255,255,255,.12);border-radius:20px;overflow:hidden;transition:all .3s;height:100%;color:#fff;}
    .food-card:hover{transform:translateY(-6px);box-shadow:0 20px 40px rgba(230,126,34,.3);border-color:var(--primary);}
    .food-card .card-img-wrap{position:relative;overflow:hidden;height:200px;}
    .food-card .card-img-wrap img{width:100%;height:100%;object-fit:cover;transition:transform .6s;}
    .food-card:hover .card-img-wrap img{transform:scale(1.08);}
    .food-card .card-body{padding:1.3rem;}
    .food-card .card-title{font-weight:700;color:#fff;margin-bottom:.5rem;}
    .food-card .card-text{color:rgba(255,255,255,.65);font-size:.875rem;line-height:1.5;}

    /* ── Price tag ── */
    .price-tag{position:absolute;top:12px;right:12px;background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff;padding:.3rem 1rem;border-radius:50px;font-weight:700;font-size:.9rem;z-index:10;box-shadow:0 4px 12px rgba(230,126,34,.35);}
    .cat-tag{position:absolute;top:12px;left:12px;background:rgba(0,0,0,.55);backdrop-filter:blur(4px);color:#fff;padding:.25rem .8rem;border-radius:50px;font-size:.72rem;font-weight:600;z-index:10;border:1px solid rgba(255,255,255,.15);}

    /* ── Item meta ── */
    .food-price{font-size:1.4rem;font-weight:800;color:var(--primary);}
    .food-origin{font-size:.8rem;color:rgba(255,255,255,.55);display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:.5rem;}
    .food-origin i{color:var(--primary);}
    .spiciness-badge{display:inline-block;padding:.15rem .6rem;border-radius:50px;font-size:.68rem;font-weight:600;}
    .spiciness-mild{background:#27ae60;color:#fff;}
    .spiciness-spicy{background:#f39c12;color:#000;}
    .spiciness-very-spicy{background:#e74c3c;color:#fff;}
    .drink-size{font-size:.8rem;color:rgba(255,255,255,.55);display:flex;align-items:center;gap:4px;}
    .drink-size i{color:var(--primary);}
    .alcohol-badge{display:inline-block;padding:.15rem .6rem;border-radius:50px;font-size:.68rem;font-weight:600;background:#e74c3c;color:#fff;}
    .age-warning{font-size:.7rem;color:#e74c3c;font-weight:600;}
    .dessert-serving{font-size:.8rem;color:rgba(255,255,255,.55);}
    .dessert-serving i{color:var(--primary);}

    /* ── Order button ── */
    .btn-order{background:linear-gradient(135deg,var(--primary),var(--primary-dark));border:none;color:#fff;font-weight:600;padding:.45rem 1.3rem;border-radius:50px;transition:all .3s;font-size:.875rem;}
    .btn-order:hover{transform:translateY(-2px);box-shadow:0 8px 20px rgba(230,126,34,.4);color:#fff;}
    .btn-order:disabled{opacity:.45;cursor:not-allowed;transform:none;box-shadow:none;}
    .btn-order-outline{background:transparent;border:2px solid var(--primary);color:var(--primary);font-weight:600;padding:.45rem 1.3rem;border-radius:50px;transition:all .3s;font-size:.875rem;}
    .btn-order-outline:hover{background:var(--primary);color:#fff;transform:translateY(-2px);}
    .btn-order-outline:disabled{opacity:.4;cursor:not-allowed;transform:none;}

    /* ── Buttons ── */
    .btn{border-radius:50px;font-weight:600;padding:.6rem 1.5rem;transition:all .3s;}
    .btn-primary{background:linear-gradient(135deg,var(--primary),var(--primary-dark));border:none;}
    .btn-primary:hover{transform:translateY(-3px);box-shadow:0 15px 30px rgba(230,126,34,.4);}
    .btn-outline-light{border:2px solid rgba(255,255,255,.5);color:#fff;}

    /* ── Modal ── */
    .modal-content{background:rgba(26,37,47,.96);backdrop-filter:blur(10px);border:1px solid rgba(255,255,255,.15);border-radius:20px;color:#fff;}
    .modal-header{background:linear-gradient(135deg,var(--primary),var(--primary-dark));border-radius:20px 20px 0 0;border-bottom:none;}
    .modal-header .btn-close{filter:brightness(0) invert(1);}
    .modal-title{color:#fff;font-weight:700;}
    .modal-footer{border-top:1px solid rgba(255,255,255,.1);}
    .modal-content .form-control,.modal-content .form-select{background:rgba(255,255,255,.1);border:1px solid rgba(255,255,255,.2);color:#fff;border-radius:12px;}
    .modal-content .form-control:focus,.modal-content .form-select:focus{background:rgba(255,255,255,.15);border-color:var(--primary);color:#fff;box-shadow:0 0 0 4px rgba(230,126,34,.15);}
    .modal-content .form-control::placeholder{color:rgba(255,255,255,.35);}
    .modal-content .form-select option{background:var(--secondary-dark);}
    .modal-content label{color:rgba(255,255,255,.8);font-weight:600;}
    .input-group .btn{background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.2);color:#fff;}
    .input-group .btn:hover{background:var(--primary);border-color:var(--primary);}
    .subtotal-box{background:rgba(230,126,34,.1);padding:1rem;border-radius:12px;border-left:4px solid var(--primary);}

    /* ── Cultural card ── */
    .cultural-card{background:rgba(26,37,47,.75);backdrop-filter:blur(10px);border:1px solid rgba(255,255,255,.12);border-radius:20px;padding:2rem;color:#fff;margin-top:2rem;}

    /* ── Developer credit ── */
    .developer-credit{text-align:center;margin-top:4rem;color:rgba(255,255,255,.6);font-size:.9rem;padding-top:1.5rem;border-top:1px solid rgba(255,255,255,.1);}
    .developer-credit i.bi-heart-fill{color:#e74c3c;animation:heartbeat 1.5s ease infinite;}
    .developer-credit strong{color:var(--primary);}
    @keyframes heartbeat{0%,100%{transform:scale(1)}25%{transform:scale(1.1)}35%{transform:scale(1.15)}45%{transform:scale(1.1)}}

    @media(max-width:768px){
      .hero h1{font-size:2rem;}
      .quick-nav-item{padding:.5rem 1rem;font-size:.85rem;}
      .category-tab{padding:.4rem 1rem;font-size:.8rem;}
    }
  </style>
</head>
<body>

<!-- ── Navbar ── -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand fw-bold" href="dashboard.php"><i class="bi bi-building me-2"></i>BAYAWAN MINI HOTEL</a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav"><span class="navbar-toggler-icon"></span></button>
    <div class="collapse navbar-collapse" id="navbarNav">
      <div class="navbar-nav ms-auto align-items-center">
        <div class="nav-item position-relative me-2">
          <a class="nav-link" href="notifications.php"><i class="bi bi-bell"></i>
            <?php if($notificationCount>0):?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.6rem;"><?=$notificationCount?></span><?php endif;?>
          </a>
        </div>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"><i class="bi bi-grid-3x3-gap-fill"></i> Management</a>
          <ul class="dropdown-menu dropdown-menu-end">
            <?php if($_SESSION['role']==='admin'):?>
              <li><a class="dropdown-item" href="admin/index.php"><i class="bi bi-shield-lock me-2"></i>Admin Panel</a></li>
              <li><hr class="dropdown-divider"></li>
            <?php endif;?>
            <li><a class="dropdown-item" href="profile.php"><i class="bi bi-person me-2"></i>Profile</a></li>
            <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
            <li><a class="dropdown-item active" href="foods.php"><i class="bi bi-egg-fried me-2"></i>Foods <span class="badge ms-1" style="background:var(--primary);color:#fff">Active</span></a></li>
            <li><a class="dropdown-item" href="my-bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings</a></li>
            <li>
              <a class="dropdown-item" href="messages.php"><i class="bi bi-envelope me-2"></i>Messages
                <?php if($unreadCount>0):?><span class="badge bg-danger rounded-pill float-end"><?=$unreadCount?></span><?php endif;?>
              </a>
            </li>
            <li><a class="dropdown-item" href="my-food-orders.php"><i class="bi bi-basket me-2"></i>My Orders</a></li>
            <li><a class="dropdown-item" href="reviews.php"><i class="bi bi-star me-2"></i>My Reviews</a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item text-danger" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
          </ul>
        </div>
      </div>
    </div>
  </div>
</nav>

<!-- ── Flash messages ── -->
<div class="container mt-3">
  <?php foreach(['food_order_success'=>'success','food_order_error'=>'danger'] as $k=>$t):?>
    <?php if(isset($_SESSION[$k])):?>
      <div class="alert alert-<?=$t?> alert-dismissible fade show">
        <i class="bi bi-<?=$t==='success'?'check-circle':'exclamation-triangle'?>-fill me-2"></i>
        <?=htmlspecialchars($_SESSION[$k])?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
      <?php unset($_SESSION[$k]);?>
    <?php endif;?>
  <?php endforeach;?>
</div>

<!-- ── Hero ── -->
<section class="hero">
  <div class="hero-content">
    <div class="welcome-badge"><i class="bi bi-egg-fried me-1"></i><?=$greeting?></div>
    <h1 class="display-4 fw-bold">Foods &amp; Drinks</h1>
    <p class="lead">Discover international cuisine, beverages &amp; desserts</p>
    <?php if($hasActiveBooking && $activeBooking):?>
      <div class="active-stay-badge">
        <i class="bi bi-check-circle-fill me-2" style="color:var(--primary)"></i>
        Room <?=htmlspecialchars($activeBooking['room_number'])?> · You can order food
      </div>
    <?php else:?>
      <div class="inactive-stay-badge">
        <i class="bi bi-exclamation-triangle-fill me-2"></i>Check in to order food
      </div>
    <?php endif;?>
  </div>
</section>

<div class="container mt-4 pb-5">

  <!-- Quick nav -->
  <div class="quick-nav" id="quickNav">
    <a href="#featured-items" class="quick-nav-item"><i class="bi bi-star-fill"></i> Featured</a>
    <a href="#foods"          class="quick-nav-item"><i class="bi bi-egg-fried"></i> Foods</a>
    <a href="#drinks"         class="quick-nav-item"><i class="bi bi-cup-straw"></i> Drinks</a>
    <a href="#desserts"       class="quick-nav-item"><i class="bi bi-cake"></i> Desserts</a>
    <a href="my-food-orders.php" class="quick-nav-item"><i class="bi bi-basket"></i> My Orders</a>
  </div>

  <!-- ── Featured ── -->
  <div id="featured-items" class="text-center mb-4">
    <h2 class="section-title-center fw-bold">Featured Items</h2>
    <p class="text-white-50 mt-4">Our most popular selections from around the world</p>
  </div>
  <div class="row g-4 mb-5">
    <?php
      $featuredMix = array_merge(array_slice($featuredFoods,0,2),array_slice($featuredDrinks,0,2),array_slice($featuredDesserts,0,2));
      shuffle($featuredMix);
      foreach(array_slice($featuredMix,0,3) as $item):
    ?>
    <div class="col-md-4">
      <div class="food-card">
        <div class="card-img-wrap">
          <img src="<?=$item['image']?>" alt="<?=htmlspecialchars($item['name'])?>">
          <span class="cat-tag"><?=$item['category']?></span>
          <span class="price-tag">₱<?=number_format($item['price'],0)?><?=$item['price_unit']??''?></span>
        </div>
        <div class="card-body">
          <h5 class="card-title"><?=htmlspecialchars($item['name'])?></h5>
          <?php if(isset($item['origin'])):?><div class="food-origin"><i class="bi bi-geo-alt-fill"></i><?=$item['origin']?><?php if(isset($item['spiciness'])):?><span class="spiciness-badge spiciness-<?=strtolower(str_replace(' ','-',$item['spiciness']))?>"><?=$item['spiciness']?></span><?php endif;?></div><?php endif;?>
          <?php if(isset($item['size'])):?><div class="d-flex align-items-center gap-2 mb-1"><span class="drink-size"><i class="bi bi-cup-straw"></i><?=$item['size']?></span><?php if(isset($item['alcohol'])):?><span class="alcohol-badge"><?=$item['alcohol']?> ABV</span><?php endif;?></div><?php endif;?>
          <?php if(isset($item['serving'])):?><div class="dessert-serving mb-1"><i class="bi bi-cake me-1"></i><?=$item['serving']?></div><?php endif;?>
          <p class="card-text mb-3"><?=htmlspecialchars($item['description'])?></p>
          <?php if(isset($item['age_restricted'])):?><div class="age-warning mb-2"><i class="bi bi-exclamation-triangle-fill me-1"></i>18+ only</div><?php endif;?>
          <div class="d-flex justify-content-between align-items-center">
            <span class="food-price">₱<?=number_format($item['price'],0)?><?=$item['price_unit']??''?></span>
            <button class="btn-order" onclick="openOrderModal('<?=addslashes($item['name'])?>',<?=$item['price']?>,'<?=$item['price_unit']??''?>')" <?=!$hasActiveBooking?'disabled':''?>><i class="bi bi-cart-plus me-1"></i>Order</button>
          </div>
        </div>
      </div>
    </div>
    <?php endforeach;?>
  </div>

  <!-- ── Foods ── -->
  <div id="foods" class="text-center mb-3">
    <h3 class="section-title-center fw-bold">Food Categories</h3>
  </div>
  <div class="text-center mt-4 mb-4">
    <div class="category-tabs" id="foodCategoryTabs">
      <span class="category-tab active" data-cat="all-foods">All Foods</span>
      <?php foreach(array_keys($foodsByCategory) as $c):?>
        <span class="category-tab" data-cat="food-<?=strtolower(str_replace(' ','-',$c))?>"><?=$c?></span>
      <?php endforeach;?>
    </div>
  </div>
  <?php foreach($foodsByCategory as $cat=>$foods):?>
  <div class="food-section mb-5" data-cat="food-<?=strtolower(str_replace(' ','-',$cat))?>">
    <h4 class="section-heading"><i class="bi bi-tag-fill"></i><?=$cat?> <span class="badge bg-primary ms-1"><?=count($foods)?></span></h4>
    <div class="row g-4">
      <?php foreach($foods as $f):?>
      <div class="col-md-6 col-lg-4">
        <div class="food-card">
          <div class="card-img-wrap">
            <img src="<?=$f['image']?>" alt="<?=htmlspecialchars($f['name'])?>">
            <span class="cat-tag"><?=$f['category']?></span>
            <span class="price-tag">₱<?=number_format($f['price'],0)?><?=$f['price_unit']??''?></span>
          </div>
          <div class="card-body">
            <h5 class="card-title"><?=htmlspecialchars($f['name'])?></h5>
            <div class="food-origin"><i class="bi bi-geo-alt-fill"></i><?=$f['origin']?><span class="spiciness-badge spiciness-<?=strtolower(str_replace(' ','-',$f['spiciness']))?>"><?=$f['spiciness']?></span></div>
            <p class="card-text mb-3"><?=htmlspecialchars($f['description'])?></p>
            <div class="d-flex justify-content-between align-items-center">
              <span class="food-price">₱<?=number_format($f['price'],0)?><?=$f['price_unit']??''?></span>
              <button class="btn-order-outline" onclick="openOrderModal('<?=addslashes($f['name'])?>',<?=$f['price']?>,'<?=$f['price_unit']??''?>')" <?=!$hasActiveBooking?'disabled':''?>><i class="bi bi-cart-plus me-1"></i>Order</button>
            </div>
          </div>
        </div>
      </div>
      <?php endforeach;?>
    </div>
  </div>
  <?php endforeach;?>

  <!-- ── Drinks ── -->
  <div id="drinks" class="text-center mb-3 mt-4">
    <h3 class="section-title-center fw-bold">Drink Categories</h3>
  </div>
  <div class="text-center mt-4 mb-4">
    <div class="category-tabs" id="drinkCategoryTabs">
      <span class="category-tab active" data-cat="all-drinks">All Drinks</span>
      <?php foreach(array_keys($drinksByCategory) as $c):?>
        <span class="category-tab" data-cat="drink-<?=strtolower(str_replace(' ','-',$c))?>"><?=$c?></span>
      <?php endforeach;?>
    </div>
  </div>
  <?php foreach($drinksByCategory as $cat=>$dks):?>
  <div class="drink-section mb-5" data-cat="drink-<?=strtolower(str_replace(' ','-',$cat))?>">
    <h4 class="section-heading"><i class="bi bi-cup-straw"></i><?=$cat?> <span class="badge bg-primary ms-1"><?=count($dks)?></span></h4>
    <div class="row g-4">
      <?php foreach($dks as $d):?>
      <div class="col-md-6 col-lg-4">
        <div class="food-card">
          <div class="card-img-wrap">
            <img src="<?=$d['image']?>" alt="<?=htmlspecialchars($d['name'])?>">
            <span class="cat-tag"><?=$d['category']?></span>
            <span class="price-tag">₱<?=number_format($d['price'],0)?></span>
          </div>
          <div class="card-body">
            <h5 class="card-title"><?=htmlspecialchars($d['name'])?></h5>
            <div class="d-flex align-items-center gap-2 mb-1">
              <span class="drink-size"><i class="bi bi-cup-straw"></i><?=$d['size']?></span>
              <?php if(isset($d['alcohol'])):?><span class="alcohol-badge"><?=$d['alcohol']?> ABV</span><?php endif;?>
            </div>
            <p class="card-text mb-2"><?=htmlspecialchars($d['description'])?></p>
            <?php if(isset($d['age_restricted'])):?><div class="age-warning mb-2"><i class="bi bi-exclamation-triangle-fill me-1"></i>18+ only</div><?php endif;?>
            <div class="d-flex justify-content-between align-items-center">
              <span class="food-price">₱<?=number_format($d['price'],0)?></span>
              <button class="btn-order-outline" onclick="openOrderModal('<?=addslashes($d['name'])?>',<?=$d['price']?>)" <?=!$hasActiveBooking?'disabled':''?>><i class="bi bi-cart-plus me-1"></i>Order</button>
            </div>
          </div>
        </div>
      </div>
      <?php endforeach;?>
    </div>
  </div>
  <?php endforeach;?>

  <!-- ── Desserts ── -->
  <div id="desserts" class="text-center mb-3 mt-4">
    <h3 class="section-title-center fw-bold">Dessert Categories</h3>
  </div>
  <div class="text-center mt-4 mb-4">
    <div class="category-tabs" id="dessertCategoryTabs">
      <span class="category-tab active" data-cat="all-desserts">All Desserts</span>
      <?php foreach(array_keys($dessertsByCategory) as $c):?>
        <span class="category-tab" data-cat="dessert-<?=strtolower(str_replace(' ','-',$c))?>"><?=$c?></span>
      <?php endforeach;?>
    </div>
  </div>
  <?php foreach($dessertsByCategory as $cat=>$dss):?>
  <div class="dessert-section mb-5" data-cat="dessert-<?=strtolower(str_replace(' ','-',$cat))?>">
    <h4 class="section-heading"><i class="bi bi-cake"></i><?=$cat?> <span class="badge bg-primary ms-1"><?=count($dss)?></span></h4>
    <div class="row g-4">
      <?php foreach($dss as $ds):?>
      <div class="col-md-6 col-lg-4">
        <div class="food-card">
          <div class="card-img-wrap">
            <img src="<?=$ds['image']?>" alt="<?=htmlspecialchars($ds['name'])?>">
            <span class="cat-tag"><?=$ds['category']?></span>
            <span class="price-tag">₱<?=number_format($ds['price'],0)?></span>
          </div>
          <div class="card-body">
            <h5 class="card-title"><?=htmlspecialchars($ds['name'])?></h5>
            <div class="dessert-serving mb-1"><i class="bi bi-cake me-1"></i><?=$ds['serving']?></div>
            <p class="card-text mb-3"><?=htmlspecialchars($ds['description'])?></p>
            <div class="d-flex justify-content-between align-items-center">
              <span class="food-price">₱<?=number_format($ds['price'],0)?></span>
              <button class="btn-order-outline" onclick="openOrderModal('<?=addslashes($ds['name'])?>',<?=$ds['price']?>)" <?=!$hasActiveBooking?'disabled':''?>><i class="bi bi-cart-plus me-1"></i>Order</button>
            </div>
          </div>
        </div>
      </div>
      <?php endforeach;?>
    </div>
  </div>
  <?php endforeach;?>

  <!-- Cultural note -->
  <div class="cultural-card">
    <div class="row align-items-center">
      <div class="col-md-8">
        <h5 class="fw-bold mb-3"><i class="bi bi-info-circle-fill me-2" style="color:var(--primary)"></i>International Cuisine at Bayawan Mini Hotel</h5>
        <p class="small mb-0" style="color:rgba(255,255,255,.6)">Experience a culinary journey around the world — from the savory adobo of the Philippines to hearty American burgers, rich Swiss fondues, and vibrant Spanish paellas. Pair your meal with international beverages, from classic sodas to sophisticated wine cocktails, and end with our delightful desserts.</p>
      </div>
      <div class="col-md-4 text-center mt-3 mt-md-0">
        <i class="bi bi-globe" style="font-size:4rem;color:var(--primary)"></i>
        <p class="small fw-bold mt-2" style="color:rgba(255,255,255,.6)">"A World of Flavors"</p>
      </div>
    </div>
  </div>

  <div class="text-center mt-5">
    <a href="dashboard.php" class="btn btn-outline-light btn-lg px-5 me-3"><i class="bi bi-arrow-left me-2"></i>Dashboard</a>
    <a href="my-food-orders.php" class="btn btn-primary btn-lg px-5"><i class="bi bi-basket me-2"></i>My Orders</a>
  </div>

  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i>
    by <strong>Klyde M Castro</strong> · <?=date('Y')?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<!-- ── Order Modal ── -->
<div class="modal fade" id="orderModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="bi bi-cart-check me-2"></i>Place Your Order</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <form method="POST" action="process-food-order.php">
        <div class="modal-body">
          <input type="hidden" name="food_name"   id="modal_food_name">
          <input type="hidden" name="price"        id="modal_food_price">
          <input type="hidden" name="price_unit"   id="modal_price_unit">
          <div class="text-center mb-4">
            <h4 class="fw-bold" id="modal_display_name"></h4>
            <span class="food-price" id="modal_display_price"></span>
            <span style="color:rgba(255,255,255,.5);font-size:.9rem;" id="modal_display_unit"></span>
          </div>
          <div class="mb-3">
            <label class="form-label">Quantity</label>
            <div class="input-group">
              <button type="button" class="btn" onclick="updateQty(-1)">−</button>
              <input type="number" name="quantity" id="qty" class="form-control text-center fw-bold" value="1" min="1" max="10" readonly>
              <button type="button" class="btn" onclick="updateQty(1)">+</button>
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label">Payment Method</label>
            <select name="payment_method" class="form-select" required>
              <option value="cash">Cash on Arrival</option>
              <option value="gcash">GCash</option>
              <option value="bank_transfer">Bank Transfer</option>
            </select>
          </div>
          <div class="mb-3">
            <label class="form-label">Special Instructions</label>
            <textarea name="special_instructions" class="form-control" rows="2" placeholder="e.g., less spicy, no ice, allergies…"></textarea>
          </div>
          <div class="subtotal-box">
            <div class="d-flex justify-content-between align-items-center">
              <span class="fw-bold">Total:</span>
              <span class="fw-bold text-primary fs-5" id="subtotal">₱0.00</span>
            </div>
          </div>
          <?php if(!$hasActiveBooking):?>
            <div class="alert alert-warning mt-3 mb-0"><i class="bi bi-exclamation-triangle-fill me-2"></i>You need to be checked in to order food.</div>
          <?php endif;?>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary" <?=!$hasActiveBooking?'disabled':''?>><i class="bi bi-check-circle me-2"></i>Place Order</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Order modal
let curPrice=0;
function openOrderModal(name,price,unit=''){
    curPrice=price;
    document.getElementById('modal_food_name').value=name;
    document.getElementById('modal_food_price').value=price;
    document.getElementById('modal_price_unit').value=unit;
    document.getElementById('modal_display_name').textContent=name;
    document.getElementById('modal_display_price').textContent='₱'+price.toLocaleString();
    document.getElementById('modal_display_unit').textContent=unit;
    document.getElementById('qty').value=1;
    calcSubtotal();
    new bootstrap.Modal(document.getElementById('orderModal')).show();
}
function updateQty(d){
    const el=document.getElementById('qty');
    el.value=Math.max(1,Math.min(10,(parseInt(el.value)||1)+d));
    calcSubtotal();
}
function calcSubtotal(){
    const n=parseInt(document.getElementById('qty').value)||1;
    document.getElementById('subtotal').textContent='₱'+(curPrice*n).toLocaleString(undefined,{minimumFractionDigits:2});
}

// Category filtering
function initTabs(tabsId,sectionClass,prefix){
    const tabs=document.querySelectorAll(`#${tabsId} .category-tab`);
    const sections=document.querySelectorAll(`.${sectionClass}`);
    tabs.forEach(tab=>{
        tab.addEventListener('click',function(){
            tabs.forEach(t=>t.classList.remove('active'));
            this.classList.add('active');
            const cat=this.dataset.cat;
            sections.forEach(s=>{s.style.display=(cat===`all-${prefix}`||s.dataset.cat===cat)?'block':'none';});
        });
    });
}
document.addEventListener('DOMContentLoaded',()=>{
    initTabs('foodCategoryTabs',   'food-section',    'foods');
    initTabs('drinkCategoryTabs',  'drink-section',   'drinks');
    initTabs('dessertCategoryTabs','dessert-section',  'desserts');
});

// Movable quick-nav
const qn=document.getElementById('quickNav');
let drag=false,sx,sy,il,it;
if(qn){
    qn.addEventListener('mousedown',e=>{if(e.target.tagName==='A')return;drag=true;sx=e.clientX;sy=e.clientY;const r=qn.getBoundingClientRect();il=r.left;it=r.top;e.preventDefault();});
    document.addEventListener('mousemove',e=>{if(!drag)return;const vw=window.innerWidth,vh=window.innerHeight,r=qn.getBoundingClientRect();qn.style.position='fixed';qn.style.left=Math.max(10,Math.min(vw-r.width-10,il+e.clientX-sx))+'px';qn.style.top=Math.max(10,Math.min(vh-r.height-10,it+e.clientY-sy))+'px';e.preventDefault();});
    document.addEventListener('mouseup',()=>{drag=false;});
    qn.addEventListener('dblclick',()=>{qn.style.position='';qn.style.left='';qn.style.top='';});
    qn.querySelectorAll('.quick-nav-item').forEach(a=>{
        a.addEventListener('click',e=>{
            const href=a.getAttribute('href');
            if(href&&href.startsWith('#')){e.preventDefault();const t=document.querySelector(href);if(t)t.scrollIntoView({behavior:'smooth'});}
        });
    });
}
setTimeout(()=>document.querySelectorAll('.alert').forEach(el=>bootstrap.Alert.getOrCreateInstance(el).close()),6000);
</script>
</body>
</html>