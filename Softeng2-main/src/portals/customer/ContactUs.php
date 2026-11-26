<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Contact Us - Bareng Cleaning Services</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.0.2/dist/css/bootstrap.min.css" rel="stylesheet">
  <style>
    body {
      min-height: 100vh;
      margin: 0;
      background: url("../../assets/image/cleaning2.png") center/cover fixed no-repeat;
      color: #fff;
      font-family: Arial, sans-serif;
    }

    .contact-page {
      max-width: 900px;
      margin: 120px auto 40px;
      padding: 20px;
    }

    .contact-card {
      padding: 40px;
      border-radius: 20px;
      background: rgba(25, 53, 80, 0.9);
      box-shadow: 0 4px 14px rgba(0, 0, 0, 0.3);
      text-align: center;
    }

    .contact-card h1 {
      margin-top: 0;
      color: #5be6ff;
    }

    .contact-card a {
      color: #5be6ff;
      font-weight: bold;
    }

    .contact-actions {
      margin-top: 30px;
    }

    .contact-actions a {
      background: #5be6ff;
      border: 1px solid #5be6ff;
      border-radius: 50px;
      box-shadow: 0 0 10px 0 rgb(19, 18, 18);
      color: #000;
      font-weight: bold;
      display: inline-block;
      margin: 5px;
      padding: 10px 25px;
      text-decoration: none;
    }
  </style>
</head>
<body>
  <?php include 'header.php'; ?>

  <main class="contact-page">
    <section class="contact-card">
      <h1>Contact Us</h1>
      <p>Have questions about our cleaning services or your appointment? We are ready to help.</p>
      <p>Email us at <a href="mailto:geordansobretodo@gmail.com">geordansobretodo@gmail.com</a></p>
      <div class="contact-actions">
        <a href="Homepage.php#divOne" class="button button4">Book Now</a>
        <a href="Homepage.php" class="button button4">Back to Home</a>
      </div>
    </section>
  </main>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.0.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
