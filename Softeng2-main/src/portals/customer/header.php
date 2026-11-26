<style>
  .customer-nav {
    background: linear-gradient(to right, rgb(144, 244, 255), rgb(9, 105, 196));
  }

  .customer-nav .button {
    background: #5be6ff;
    border: 1px solid #5be6ff;
    border-radius: 50px;
    box-shadow: 0 0 10px 0 rgb(19, 18, 18);
    color: #000;
    cursor: pointer;
    display: inline-block;
    font-size: 1em;
    font-weight: bold;
    margin: 2px 2px 2px 30px;
    padding: 10px 25px;
    text-decoration: none;
    transition: all 0.3s ease-out;
  }

  .customer-nav .nav-link {
    font-size: 18px;
  }

  .customer-nav .nav-link:hover {
    background-color: #1b7895;
    border-radius: 15px;
    color: #fff;
    font-weight: bold;
  }

  @media screen and (max-width: 500px) {
    .customer-nav .button {
      margin-top: 20px;
    }
  }
</style>

<nav class="customer-nav main-header navbar fixed-top navbar-expand-md navbar-dark elevation-4">
  <a href="Homepage.php" class="navbar-brand" aria-label="Bareng Cleaning Services home">
    <img src="../../assets/image/headerbareng.png" alt="Bareng Cleaning Services" style="width:45px;height:45px;margin-left:20px;border-radius:50%;object-fit:cover;">
    <span style="margin-left:8px;font-weight:700;">Bareng Cleaning Services</span>
  </a>

  <button class="navbar-toggler" type="button" data-toggle="collapse"
          data-target="#navbarCollapse" aria-controls="navbarCollapse"
          aria-expanded="false" aria-label="Toggle navigation">
    <span class="navbar-toggler-icon"></span>
  </button>

  <div class="collapse navbar-collapse" id="navbarCollapse">
    <ul class="navbar-nav ml-auto">
      <li class="nav-item"><a href="Homepage.php" class="nav-link">HOME</a></li>
      <li class="nav-item"><a href="Homepage.php#about" class="nav-link">ABOUT</a></li>
      <li class="nav-item"><a href="services.php" class="nav-link">SERVICES</a></li>
      <li class="nav-item"><a href="ContactUs.php" class="nav-link">CONTACT US</a></li>
    </ul>
    <a href="Homepage.php#divOne" class="button">Book Now</a>
  </div>
</nav>
