<?php
// Shown for a page with no view. Never fall back to Home: it is the financial dashboard.
if (!headers_sent()) http_response_code(404);
?>
<div class="card" style="max-width:520px">
  <h1 class="card-title">Page not found</h1>
  <p>That page does not exist or has moved.</p>
  <p><a href="/?page=user-dashboard">Back to your dashboard</a></p>
</div>
