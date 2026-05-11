<?php
require_once 'config.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Bayawan Mini Hotel - Your Home Away from Home</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <style>
    :root {
      --primary: #e67e22;
      --dark: #2c3e50;
      --light-bg: rgba(255, 255, 255, 0.95);
      --success: #27ae60;
    }
   
    * {
      margin: 0;
      padding: 0;
      box-sizing: border-box;
    }
   
    body {
      font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
      overflow-x: hidden;
      color: #333;
    }
   
    /* Hero Section with Video Background */
    .hero {
      position: relative;
      height: 100vh;
      display: flex;
      align-items: center;
      justify-content: center;
      text-align: center;
      color: white;
      overflow: hidden;
    }
   
    #bg-video {
      position: absolute;
      top: 50%;
      left: 50%;
      min-width: 100%;
      min-height: 100%;
      width: auto;
      height: auto;
      transform: translateX(-50%) translateY(-50%);
      z-index: -2;
      object-fit: cover;
    }
   
    .hero::before {
      content: "";
      position: absolute;
      top: 0;
      left: 0;
      width: 100%;
      height: 100%;
      background: linear-gradient(135deg, rgba(0,0,0,0.7) 0%, rgba(0,0,0,0.5) 100%);
      z-index: -1;
    }
   
    .hero-content {
      max-width: 900px;
      padding: 2rem;
      animation: fadeInUp 1.5s ease;
    }
   
    .hero h1 {
      font-size: 4.5rem;
      font-weight: 800;
      margin-bottom: 1rem;
      text-shadow: 2px 2px 15px rgba(0,0,0,0.5);
      letter-spacing: 2px;
    }
   
    .hero .subtitle {
      font-size: 1.5rem;
      margin-bottom: 2rem;
      text-shadow: 1px 1px 10px rgba(0,0,0,0.5);
      font-weight: 300;
    }
   
    .hero .divider {
      width: 100px;
      height: 4px;
      background: var(--primary);
      margin: 2rem auto;
      border-radius: 2px;
    }
   
    @keyframes fadeInUp {
      from {
        opacity: 0;
        transform: translateY(30px);
      }
      to {
        opacity: 1;
        transform: translateY(0);
      }
    }
   
    /* Floating Navigation */
    .navbar {
      position: fixed;
      top: 0;
      left: 0;
      right: 0;
      z-index: 1000;
      background: transparent;
      transition: all 0.3s ease;
      padding: 1.5rem 0;
    }
   
    .navbar.scrolled {
      background: rgba(44, 62, 80, 0.95);
      backdrop-filter: blur(10px);
      padding: 0.8rem 0;
      box-shadow: 0 5px 20px rgba(0,0,0,0.1);
    }
   
    .navbar-brand {
      font-weight: 800;
      font-size: 1.8rem;
      color: white !important;
      letter-spacing: 1px;
    }
   
    .navbar-brand i {
      color: var(--primary);
      margin-right: 10px;
    }
   
    .nav-link {
      color: white !important;
      font-weight: 600;
      margin: 0 1rem;
      padding: 0.5rem 0 !important;
      position: relative;
      transition: all 0.3s ease;
    }
   
    .nav-link::after {
      content: '';
      position: absolute;
      bottom: 0;
      left: 50%;
      transform: translateX(-50%);
      width: 0;
      height: 3px;
      background: var(--primary);
      transition: width 0.3s ease;
    }
   
    .nav-link:hover::after {
      width: 100%;
    }
   
    .btn-outline-light {
      border-width: 2px;
      font-weight: 600;
      padding: 0.5rem 2rem;
      transition: all 0.3s ease;
    }
   
    .btn-outline-light:hover {
      background: var(--primary);
      border-color: var(--primary);
      transform: translateY(-3px);
      box-shadow: 0 10px 20px rgba(0,0,0,0.2);
    }
   
    .btn-primary {
      background: var(--primary);
      border: none;
      padding: 0.8rem 2.5rem;
      font-weight: 600;
      transition: all 0.3s ease;
    }
   
    .btn-primary:hover {
      background: #d35400;
      transform: translateY(-3px);
      box-shadow: 0 10px 20px rgba(230, 126, 34, 0.3);
    }
   
    /* Sections */
    section {
      padding: 80px 0;
    }
   
    .section-title {
      text-align: center;
      margin-bottom: 60px;
    }
   
    .section-title h2 {
      font-size: 2.5rem;
      font-weight: 700;
      color: var(--dark);
      position: relative;
      display: inline-block;
      padding-bottom: 15px;
    }
   
    .section-title h2::after {
      content: '';
      position: absolute;
      bottom: 0;
      left: 50%;
      transform: translateX(-50%);
      width: 80px;
      height: 4px;
      background: var(--primary);
      border-radius: 2px;
    }
   
    .section-title p {
      color: #666;
      font-size: 1.1rem;
      margin-top: 15px;
    }
   
    /* About Section */
    #about {
      background: #f9f9f9;
    }
   
    .about-img {
      border-radius: 20px;
      overflow: hidden;
      box-shadow: 0 20px 40px rgba(0,0,0,0.1);
      transition: all 0.3s ease;
    }
   
    .about-img:hover {
      transform: scale(1.02);
      box-shadow: 0 30px 60px rgba(230, 126, 34, 0.2);
    }
   
    .about-img img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }
   
    .about-content {
      padding: 2rem;
    }
   
    .about-content h3 {
      font-size: 2rem;
      font-weight: 700;
      color: var(--dark);
      margin-bottom: 1.5rem;
    }
   
    .about-content p {
      color: #666;
      line-height: 1.8;
      margin-bottom: 1.5rem;
    }
   
    .feature-list {
      list-style: none;
      padding: 0;
    }
   
    .feature-list li {
      margin-bottom: 1rem;
      display: flex;
      align-items: center;
    }
   
    .feature-list i {
      color: var(--primary);
      font-size: 1.2rem;
      margin-right: 1rem;
    }
   
    /* Room Cards */
    .room-card {
      background: white;
      border-radius: 20px;
      overflow: hidden;
      box-shadow: 0 15px 30px rgba(0,0,0,0.1);
      transition: all 0.3s ease;
      margin-bottom: 30px;
    }
   
    .room-card:hover {
      transform: translateY(-10px);
      box-shadow: 0 30px 60px rgba(230, 126, 34, 0.15);
    }
   
    .room-img {
      height: 250px;
      overflow: hidden;
      position: relative;
    }
   
    .room-img img {
      width: 100%;
      height: 100%;
      object-fit: cover;
      transition: transform 0.5s ease;
    }
   
    .room-card:hover .room-img img {
      transform: scale(1.1);
    }
   
    .room-img .price-tag {
      position: absolute;
      top: 20px;
      right: 20px;
      background: var(--primary);
      color: white;
      padding: 0.5rem 1rem;
      border-radius: 50px;
      font-weight: 600;
      font-size: 1.1rem;
      z-index: 2;
    }
   
    .room-content {
      padding: 1.5rem;
    }
   
    .room-content h4 {
      font-size: 1.3rem;
      font-weight: 700;
      margin-bottom: 0.5rem;
      color: var(--dark);
    }
   
    .room-content p {
      color: #666;
      margin-bottom: 1rem;
    }
   
    .room-features {
      display: flex;
      gap: 1rem;
      margin-bottom: 1rem;
      color: #888;
      font-size: 0.9rem;
    }
   
    .room-features i {
      color: var(--primary);
      margin-right: 5px;
    }
   
    /* Services Section */
    #services {
      background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
    }
   
    .service-card {
      background: white;
      padding: 2.5rem 2rem;
      border-radius: 20px;
      text-align: center;
      box-shadow: 0 15px 30px rgba(0,0,0,0.05);
      transition: all 0.3s ease;
      height: 100%;
    }
   
    .service-card:hover {
      transform: translateY(-10px);
      box-shadow: 0 30px 60px rgba(230, 126, 34, 0.1);
    }
   
    .service-card i {
      font-size: 3rem;
      color: var(--primary);
      margin-bottom: 1.5rem;
    }
   
    .service-card h4 {
      font-size: 1.3rem;
      font-weight: 700;
      margin-bottom: 1rem;
      color: var(--dark);
    }
   
    .service-card p {
      color: #666;
      margin-bottom: 0;
    }
   
    /* Testimonials */
    .testimonial-card {
      background: white;
      padding: 2rem;
      border-radius: 20px;
      box-shadow: 0 15px 30px rgba(0,0,0,0.05);
      margin-bottom: 30px;
    }
   
    .testimonial-card .rating {
      color: #ffc107;
      margin-bottom: 1rem;
    }
   
    .testimonial-card p {
      font-style: italic;
      color: #666;
      margin-bottom: 1.5rem;
      line-height: 1.8;
    }
   
    .testimonial-card .guest {
      display: flex;
      align-items: center;
    }
   
    .testimonial-card .guest-img {
      width: 60px;
      height: 60px;
      border-radius: 50%;
      overflow: hidden;
      margin-right: 1rem;
    }
   
    .testimonial-card .guest-img img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }
   
    .testimonial-card .guest-info h5 {
      font-weight: 700;
      margin-bottom: 0.2rem;
      color: var(--dark);
    }
   
    .testimonial-card .guest-info span {
      color: #888;
      font-size: 0.9rem;
    }
   
    /* Call to Action */
    .cta-section {
      background: linear-gradient(135deg, var(--dark), #34495e);
      color: white;
      padding: 80px 0;
      text-align: center;
    }
   
    .cta-section h2 {
      font-size: 2.5rem;
      font-weight: 700;
      margin-bottom: 1rem;
    }
   
    .cta-section p {
      font-size: 1.2rem;
      margin-bottom: 2rem;
      opacity: 0.9;
    }
   
    .cta-buttons .btn {
      margin: 0 10px;
      padding: 1rem 2.5rem;
    }
   
    /* Footer */
    footer {
      background: #1a252f;
      color: white;
      padding: 60px 0 20px;
    }
   
    .footer-widget {
      margin-bottom: 30px;
    }
   
    .footer-widget h4 {
      font-size: 1.2rem;
      font-weight: 700;
      margin-bottom: 1.5rem;
      position: relative;
      padding-bottom: 10px;
    }
   
    .footer-widget h4::after {
      content: '';
      position: absolute;
      bottom: 0;
      left: 0;
      width: 40px;
      height: 3px;
      background: var(--primary);
    }
   
    .footer-widget p {
      color: #b0b0b0;
      line-height: 1.8;
    }
   
    .footer-links {
      list-style: none;
      padding: 0;
    }
   
    .footer-links li {
      margin-bottom: 0.8rem;
    }
   
    .footer-links a {
      color: #b0b0b0;
      text-decoration: none;
      transition: color 0.3s ease;
    }
   
    .footer-links a:hover {
      color: var(--primary);
    }
   
    .social-links {
      display: flex;
      gap: 1rem;
      margin-top: 1rem;
    }
   
    .social-links a {
      width: 40px;
      height: 40px;
      background: rgba(255,255,255,0.1);
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      color: white;
      text-decoration: none;
      transition: all 0.3s ease;
    }
   
    .social-links a:hover {
      background: var(--primary);
      transform: translateY(-3px);
    }
   
    .copyright {
      text-align: center;
      padding-top: 40px;
      margin-top: 40px;
      border-top: 1px solid rgba(255,255,255,0.1);
      color: #b0b0b0;
    }
   
    .copyright strong {
      color: var(--primary);
    }
   
    /* Terms Modal Styles */
    .terms-modal .modal-content {
      border-radius: 20px;
      border: none;
      overflow: hidden;
    }
   
    .terms-modal .modal-header {
      background: linear-gradient(135deg, var(--dark), #34495e);
      color: white;
      border-bottom: 3px solid var(--primary);
      padding: 1.2rem 1.5rem;
    }
   
    .terms-modal .modal-header .btn-close {
      filter: brightness(0) invert(1);
    }
   
    .terms-modal .modal-title {
      font-weight: 700;
    }
   
    .terms-modal .modal-title i {
      color: var(--primary);
      margin-right: 8px;
    }
   
    .terms-modal .modal-body {
      padding: 1.5rem;
      max-height: 70vh;
      overflow-y: auto;
      font-size: 0.9rem;
      line-height: 1.6;
    }
   
    .terms-modal .modal-body h5 {
      color: var(--primary);
      font-weight: 700;
      margin-top: 1.2rem;
      margin-bottom: 0.8rem;
      font-size: 1rem;
    }
   
    .terms-modal .modal-body h5:first-child {
      margin-top: 0;
    }
   
    .terms-modal .modal-body ul, 
    .terms-modal .modal-body ol {
      padding-left: 1.2rem;
      margin-bottom: 1rem;
    }
   
    .terms-modal .modal-body li {
      margin-bottom: 0.3rem;
    }
   
    .terms-modal .modal-body strong {
      color: var(--primary);
    }
   
    .terms-modal .modal-footer {
      border-top: 1px solid rgba(0,0,0,0.05);
      padding: 1rem 1.5rem;
    }
   
    .terms-link {
      text-decoration: none;
      transition: color 0.3s ease;
    }
   
    .terms-link:hover {
      color: var(--primary);
      text-decoration: underline;
    }
   
    /* Responsive */
    @media (max-width: 768px) {
      .hero h1 {
        font-size: 2.5rem;
      }
     
      .hero .subtitle {
        font-size: 1.1rem;
      }
     
      .section-title h2 {
        font-size: 2rem;
      }
     
      .cta-buttons .btn {
        display: block;
        margin: 10px 0;
      }
    }
  </style>
</head>
<body>
<!-- Navigation -->
<nav class="navbar navbar-expand-lg navbar-dark" id="mainNav">
  <div class="container">
    <a class="navbar-brand" href="index.php">
      <i class="bi bi-building"></i>BAYAWAN MINI HOTEL
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="navbarNav">
      <ul class="navbar-nav mx-auto">
        <li class="nav-item">
          <a class="nav-link" href="#home">Home</a>
        </li>
        <li class="nav-item">
          <a class="nav-link" href="#about">About</a>
        </li>
        <li class="nav-item">
          <a class="nav-link" href="#rooms">Rooms</a>
        </li>
        <li class="nav-item">
          <a class="nav-link" href="#services">Services</a>
        </li>
        <li class="nav-item">
          <a class="nav-link" href="#contact">Contact</a>
        </li>
      </ul>
      <div class="d-flex gap-2">
        <a href="login.php" class="btn btn-outline-light">Sign In</a>
        <a href="register.php" class="btn btn-primary">Register</a>
      </div>
    </div>
  </div>
</nav>

<!-- Hero Section -->
<section id="home" class="hero">
  <video autoplay muted loop playsinline id="bg-video" poster="pics/new.jpg">
    <source src="pics/hotel-video.mp4" type="video/mp4">
    Your browser does not support the video tag.
  </video>
  <div class="hero-content">
    <h1>BAYAWAN MINI HOTEL</h1>
    <div class="divider"></div>
    <p class="subtitle">Your Home Away from Home in the Heart of Bayawan City</p>
    <div class="mt-5">
      <a href="#rooms" class="btn btn-primary btn-lg me-3">View Rooms</a>
      <a href="register.php" class="btn btn-outline-light btn-lg">Book Now</a>
    </div>
  </div>
</section>

<!-- About Section -->
<section id="about">
  <div class="container">
    <div class="row align-items-center">
      <div class="col-lg-6 mb-4 mb-lg-0">
        <div class="about-img">
          <img src="pics/front2.jpg" alt="Bayawan Mini Hotel" class="img-fluid">
        </div>
      </div>
      <div class="col-lg-6">
        <div class="about-content">
          <h3>Welcome to Bayawan Mini Hotel</h3>
          <p>Nestled in the vibrant heart of Bayawan City, Negros Oriental, Bayawan Mini Hotel offers a perfect blend of comfort, convenience, and genuine Filipino hospitality. Whether you're traveling for business or leisure, our hotel provides a warm and welcoming atmosphere that feels like home.</p>
          <p>Our mission is to provide clean, comfortable, and budget-friendly accommodations without compromising on quality. With easy access to local markets, restaurants, beaches, and tourist attractions, we're the perfect base for your Negros Oriental adventure.</p>
         
          <ul class="feature-list">
            <li><i class="bi bi-check-circle-fill"></i> Affordable rates without compromising quality</li>
            <li><i class="bi bi-check-circle-fill"></i> Central location – easy access to everything in Bayawan</li>
            <li><i class="bi bi-check-circle-fill"></i> Clean, modern rooms with essential amenities</li>
            <li><i class="bi bi-check-circle-fill"></i> 24/7 friendly staff ready to assist you</li>
          </ul>
         
          <a href="#rooms" class="btn btn-primary mt-3">Explore Our Rooms</a>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- Rooms Section -->
<section id="rooms">
  <div class="container">
    <div class="section-title">
      <h2>Our Rooms & Rates</h2>
      <p>Choose the perfect accommodation for your stay in Bayawan</p>
    </div>
   
    <div class="row">
      <!-- Standard Room -->
      <div class="col-md-4">
        <div class="room-card">
          <div class="room-img">
            <img src="pics/1.jpg" alt="Standard Room">
            <span class="price-tag">₱1,800/night</span>
          </div>
          <div class="room-content">
            <h4>Standard Room</h4>
            <div class="room-features">
              <span><i class="bi bi-person"></i> 2 Guests</span>
              <span><i class="bi bi-wifi"></i> Free WiFi</span>
            </div>
            <p>Comfortable room with choice of double or twin beds, perfect for solo travelers or couples visiting Bayawan.</p>
            <a href="register.php" class="btn btn-primary w-100">Book Now</a>
          </div>
        </div>
      </div>
     
      <!-- Deluxe Room -->
      <div class="col-md-4">
        <div class="room-card">
          <div class="room-img">
            <img src="pics/front4.jpg" alt="Deluxe Room">
            <span class="price-tag">₱2,300/night</span>
          </div>
          <div class="room-content">
            <h4>Deluxe Room</h4>
            <div class="room-features">
              <span><i class="bi bi-person"></i> 2 Guests</span>
              <span><i class="bi bi-tv"></i> Cable TV</span>
            </div>
            <p>Spacious room with modern design, private balcony, refrigerator, and work desk – ideal for longer stays in Bayawan City.</p>
            <a href="register.php" class="btn btn-primary w-100">Book Now</a>
          </div>
        </div>
      </div>
     
      <!-- Garden Room -->
      <div class="col-md-4">
        <div class="room-card">
          <div class="room-img">
            <img src="pics/front5.jpg" alt="Garden Room">
            <span class="price-tag">₱2,300/night</span>
          </div>
          <div class="room-content">
            <h4>Garden Room</h4>
            <div class="room-features">
              <span><i class="bi bi-person"></i> 2 Guests</span>
              <span><i class="bi bi-tree"></i> Garden View</span>
            </div>
            <p>Enjoy your private garden balcony with beautiful views of our landscaped gardens in the heart of Bayawan.</p>
            <a href="register.php" class="btn btn-primary w-100">Book Now</a>
          </div>
        </div>
      </div>
    </div>
   
    <div class="text-center mt-4">
      <a href="register.php" class="btn btn-outline-primary btn-lg">View All Rooms & Rates</a>
    </div>
  </div>
</section>

<!-- Services Section -->
<section id="services">
  <div class="container">
    <div class="section-title">
      <h2>Our Services</h2>
      <p>Everything you need for a comfortable stay in Bayawan</p>
    </div>
   
    <div class="row g-4">
      <div class="col-md-4">
        <div class="service-card">
          <i class="bi bi-wifi"></i>
          <h4>Free High-Speed WiFi</h4>
          <p>Stay connected with our complimentary high-speed internet access throughout the hotel.</p>
        </div>
      </div>
      <div class="col-md-4">
        <div class="service-card">
          <i class="bi bi-cup-hot"></i>
          <h4>Restaurant & Dining</h4>
          <p>Enjoy delicious Filipino cuisine and refreshing beverages at our on-site dining area.</p>
        </div>
      </div>
      <div class="col-md-4">
        <div class="service-card">
          <i class="bi bi-clock"></i>
          <h4>24/7 Front Desk</h4>
          <p>Our friendly staff is always available to assist you, day or night.</p>
        </div>
      </div>
      <div class="col-md-4">
        <div class="service-card">
          <i class="bi bi-shield-check"></i>
          <h4>Safety Deposit Box</h4>
          <p>Keep your valuables secure with in-room safety deposit boxes.</p>
        </div>
      </div>
       <div class="col-md-4">
        <div class="service-card">
          <i class="bi bi-scissors"></i>
          <h4>Laundry Service</h4>
          <p>Keep your clothes fresh and clean with our quick and affordable laundry service.</p>
        </div>
      </div>
      <div class="col-md-4">
        <div class="service-card">
          <i class="bi bi-cone-striped"></i>
          <h4>Event Venue Rental</h4>
          <p>Host your special occasions in our versatile event spaces for gatherings, meetings, and celebrations.</p>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- Testimonials -->
<section id="testimonials">
  <div class="container">
    <div class="section-title">
      <h2>What Our Guests Say</h2>
      <p>Real experiences from real guests in Bayawan</p>
    </div>
   
    <div class="row">
      <div class="col-md-4">
        <div class="testimonial-card">
          <div class="rating">
            <i class="bi bi-star-fill"></i><i class="bi bi-star-fill"></i><i class="bi bi-star-fill"></i><i class="bi bi-star-fill"></i><i class="bi bi-star-fill"></i>
          </div>
          <p>"Clean rooms, friendly staff, and great location in Bayawan! The adobo was amazing and the staff went above and beyond to make our stay comfortable."</p>
          <div class="guest">
            <div class="guest-img">
              <img src="pics/guest1.jpg" alt="Guest" onerror="this.src='https://via.placeholder.com/60'">
            </div>
            <div class="guest-info">
              <h5>Maria Santos</h5>
              <span>Dumaguete City</span>
            </div>
          </div>
        </div>
      </div>
      <div class="col-md-4">
        <div class="testimonial-card">
          <div class="rating">
            <i class="bi bi-star-fill"></i><i class="bi bi-star-fill"></i><i class="bi bi-star-fill"></i><i class="bi bi-star-fill"></i><i class="bi bi-star-fill"></i>
          </div>
          <p>"Perfect home base for exploring Negros Oriental! The rooms are clean, the food is delicious, and the location is convenient to everything in Bayawan."</p>
          <div class="guest">
            <div class="guest-img">
              <img src="pics/guest2.jpg" alt="Guest" onerror="this.src='https://via.placeholder.com/60'">
            </div>
            <div class="guest-info">
              <h5>John Smith</h5>
              <span>California, USA</span>
            </div>
          </div>
        </div>
      </div>
      <div class="col-md-4">
        <div class="testimonial-card">
          <div class="rating">
            <i class="bi bi-star-fill"></i><i class="bi bi-star-fill"></i><i class="bi bi-star-fill"></i><i class="bi bi-star-fill"></i><i class="bi bi-star-fill"></i>
          </div>
          <p>"Great value for money in Bayawan! The staff were incredibly helpful and the rooms were spotless. Will definitely stay here again."</p>
          <div class="guest">
            <div class="guest-img">
              <img src="pics/guest3.jpg" alt="Guest" onerror="this.src='https://via.placeholder.com/60'">
            </div>
            <div class="guest-info">
              <h5>David Lee</h5>
              <span>Singapore</span>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- Call to Action -->
<section class="cta-section">
  <div class="container">
    <h2>Ready to Experience Bayawan?</h2>
    <p>Book your stay now and enjoy the best of Filipino hospitality</p>
    <div class="cta-buttons">
      <a href="register.php" class="btn btn-primary btn-lg">Create Account</a>
      <a href="login.php" class="btn btn-outline-light btn-lg">Sign In</a>
    </div>
  </div>
</section>

<!-- Contact Section -->
<section id="contact">
  <div class="container">
    <div class="section-title">
      <h2>Contact Us</h2>
      <p>We'd love to hear from you</p>
    </div>
   
    <div class="row">
      <div class="col-md-4 mb-4">
        <div class="service-card">
          <i class="bi bi-geo-alt-fill"></i>
          <h4>Location</h4>
          <p>Bayawan City, Negros Oriental<br>Philippines</p>
        </div>
      </div>
      <div class="col-md-4 mb-4">
        <div class="service-card">
          <i class="bi bi-telephone-fill"></i>
          <h4>Phone</h4>
          <p>+63 977 022 2489<br>+63 (35) 430 1234</p>
        </div>
      </div>
      <div class="col-md-4 mb-4">
        <div class="service-card">
          <i class="bi bi-envelope-fill"></i>
          <h4>Email</h4>
          <p>minihotelbayawan@gmail.com<br>reservations@bayawanminihotel.com</p>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- Footer -->
<footer>
  <div class="container">
    <div class="row">
      <div class="col-md-4">
        <div class="footer-widget">
          <h4>About Bayawan Mini Hotel</h4>
          <p>Your home away from home in the heart of Bayawan City. We provide clean, comfortable, and affordable accommodations with genuine Filipino hospitality.</p>
        </div>
      </div>
      <div class="col-md-2">
        <div class="footer-widget">
          <h4>Quick Links</h4>
          <ul class="footer-links">
            <li><a href="#home">Home</a></li>
            <li><a href="#about">About Us</a></li>
            <li><a href="#rooms">Rooms</a></li>
            <li><a href="#services">Services</a></li>
            <li><a href="#contact">Contact</a></li>
          </ul>
        </div>
      </div>
      <div class="col-md-3">
        <div class="footer-widget">
          <h4>Our Rooms</h4>
          <ul class="footer-links">
            <li><a href="#rooms">Standard Room</a></li>
            <li><a href="#rooms">Deluxe Room</a></li>
            <li><a href="#rooms">Garden Room</a></li>
            <li><a href="#rooms">Tudor Apartelle</a></li>
            <li><a href="#rooms">Swiss Apartelle</a></li>
          </ul>
        </div>
      </div>
      <div class="col-md-3">
        <div class="footer-widget">
          <h4>Follow Us</h4>
          <p>Stay connected on social media</p>
          <div class="social-links">
            <a href="#"><i class="bi bi-facebook"></i></a>
            <a href="#"><i class="bi bi-instagram"></i></a>
            <a href="#"><i class="bi bi-twitter-x"></i></a>
            <a href="#"><i class="bi bi-tiktok"></i></a>
          </div>
          <div class="mt-3">
            <a href="#" class="terms-link" data-bs-toggle="modal" data-bs-target="#termsModal">
              <i class="bi bi-file-text me-1"></i>Terms & Conditions
            </a>
          </div>
        </div>
      </div>
    </div>
   
    <div class="copyright">
      <p>© <?= date('Y') ?> Bayawan Mini Hotel. All rights reserved. | Developed by <strong>Klyde M Castro</strong></p>
    </div>
  </div>
</footer>

<!-- Terms and Conditions Modal -->
<div class="modal fade terms-modal" id="termsModal" tabindex="-1" aria-labelledby="termsModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-scrollable modal-lg">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="termsModalLabel">
          <i class="bi bi-file-text-fill"></i> Terms and Conditions
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p><strong>Welcome to Bayawan Mini Hotel Management System.</strong> By registering an account, you agree to these Terms of Service.</p>

        <h5>1. USER ACCOUNT</h5>
        <ul>
          <li>You must provide accurate, complete, and current information during registration.</li>
          <li>You are solely responsible for maintaining the confidentiality of your account credentials.</li>
          <li>You agree to notify hotel staff immediately of any unauthorized use of your account.</li>
          <li>Bayawan Mini Hotel reserves the right to suspend or terminate accounts that violate these terms.</li>
        </ul>

        <h5>2. BOOKING & RESERVATION POLICY</h5>
        <ul>
          <li>All room reservations are subject to availability at the time of booking.</li>
          <li>Room rates are displayed in Philippine Pesos (₱ PHP) and include applicable taxes.</li>
          <li>Check-in time: <strong>2:00 PM</strong> | Check-out time: <strong>12:00 PM (Noon)</strong></li>
          <li>Early check-in and late check-out requests are subject to availability and may incur additional charges.</li>
          <li>A valid government-issued ID is required upon check-in for identity verification.</li>
        </ul>

        <h5>3. PAYMENT TERMS</h5>
        <ul>
          <li>Accepted payment methods: <strong>Cash on Arrival, GCash, Bank Transfer</strong></li>
          <li>For online bookings, a payment record is created with "pending" status until payment is confirmed.</li>
          <li>Room rates are charged according to the selected room type and number of nights.</li>
          <li>Additional charges (food orders, room extensions, etc.) will be added to your booking total.</li>
          <li>All transactions are processed securely in compliance with Philippine banking regulations.</li>
        </ul>

        <h5>4. CANCELLATION & REFUND POLICY</h5>
        <ul>
          <li><strong>Standard Rate:</strong> Free cancellation up to 48 hours before check-in.</li>
          <li>Cancellations within 48 hours of check-in will incur a one-night charge.</li>
          <li><strong>No-Show Policy:</strong> Failure to arrive on scheduled check-in date will result in full charges for the entire booking.</li>
          <li>Refunds, when applicable, will be processed within 7-14 business days to the original payment method.</li>
          <li>To cancel a booking, please use the "My Bookings" section in your dashboard or contact hotel staff.</li>
        </ul>

        <h5>5. FOOD & BEVERAGE ORDERS</h5>
        <ul>
          <li>Food orders can only be placed while you are <strong>actively checked in</strong> to a room.</li>
          <li>Orders are processed based on availability and preparation times shown on the menu.</li>
          <li>Special dietary requests or allergies should be noted in the "Special Instructions" field.</li>
          <li>Food order payments are processed separately and can be paid online or upon delivery.</li>
          <li>For alcoholic beverages, you confirm that you are of legal drinking age (18+ in the Philippines).</li>
        </ul>

        <h5>6. STAY EXTENSIONS & ROOM CHANGES</h5>
        <ul>
          <li>Stay extension requests are subject to room availability and require staff approval.</li>
          <li>Additional costs for extensions will be calculated based on the current room rate.</li>
          <li>Room change requests are reviewed by staff and must be approved before moving to the new room.</li>
          <li>Approved room changes may affect your total price if the new room has a different rate.</li>
          <li>You will receive notifications about the status of your extension and room change requests.</li>
        </ul>

        <h5>7. GUEST CONDUCT & LIABILITY</h5>
        <ul>
          <li>Guests are expected to behave respectfully towards hotel staff and other guests.</li>
          <li>Any damage to hotel property caused by guests will be charged to the guest's account.</li>
          <li>Smoking is strictly prohibited in all indoor areas. A cleaning fee will be charged for violations.</li>
          <li>The hotel is not liable for loss, theft, or damage to personal belongings. Please secure valuables.</li>
        </ul>

        <h5>8. REVIEWS & FEEDBACK</h5>
        <ul>
          <li>Guests may submit reviews and ratings after checking out from their stay.</li>
          <li>Reviews are subject to admin approval before being publicly visible.</li>
          <li>Feedback submissions help us improve our services and will be reviewed by management.</li>
          <li>Offensive or inappropriate reviews will be removed without notice.</li>
        </ul>

        <h5>9. PRIVACY & DATA PROTECTION</h5>
        <ul>
          <li>We collect and process personal data in accordance with the <strong>Data Privacy Act of 2012 (RA 10173)</strong>.</li>
          <li>Your information is used for reservation management, communication, and service improvement.</li>
          <li>We do not sell or share your personal information with third parties.</li>
          <li>You have the right to access, correct, or request deletion of your personal data by contacting us.</li>
        </ul>

        <h5>10. NOTIFICATIONS & COMMUNICATIONS</h5>
        <ul>
          <li>By registering, you agree to receive notifications about your bookings, payments, and promotions.</li>
          <li>You can manage your notification preferences in your account settings.</li>
          <li>Important booking-related notifications cannot be disabled as they are necessary for service delivery.</li>
        </ul>

        <h5>11. MODIFICATIONS TO TERMS</h5>
        <ul>
          <li>Bayawan Mini Hotel reserves the right to modify these Terms at any time without prior notice.</li>
          <li>Continued use of our services after changes constitutes acceptance of the modified terms.</li>
          <li>Material changes will be communicated via email or dashboard notifications.</li>
        </ul>

        <h5>12. GOVERNING LAW</h5>
        <ul>
          <li>These Terms shall be governed by the laws of the <strong>Republic of the Philippines</strong>.</li>
          <li>Any disputes shall be subject to the exclusive jurisdiction of the courts of <strong>Bayawan City, Negros Oriental, Philippines</strong>.</li>
        </ul>

        <h5>13. CONTACT INFORMATION</h5>
        <ul>
          <li>📧 Email: <strong>bayawanminihotel@gmail.com</strong></li>
          <li>📞 Phone: <strong>+63 977 022 2489</strong></li>
          <li>📍 Address: <strong>Bayawan City, Negros Oriental, Philippines</strong></li>
        </ul>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-primary" data-bs-dismiss="modal">
          <i class="bi bi-check-circle me-2"></i>I understand
        </button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Navbar scroll effect
window.addEventListener('scroll', function() {
  const nav = document.getElementById('mainNav');
  if (window.scrollY > 50) {
    nav.classList.add('scrolled');
  } else {
    nav.classList.remove('scrolled');
  }
});

// Smooth scrolling for anchor links
document.querySelectorAll('a[href^="#"]').forEach(anchor => {
  anchor.addEventListener('click', function (e) {
    e.preventDefault();
    const target = document.querySelector(this.getAttribute('href'));
    if (target) {
      target.scrollIntoView({
        behavior: 'smooth',
        block: 'start'
      });
    }
  });
});
</script>
</body>
</html>