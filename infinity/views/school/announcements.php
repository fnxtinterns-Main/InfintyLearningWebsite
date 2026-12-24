<?php
// views/school/announcements.php
// Reuses the admin announcements view — it branches on Auth::isSuperAdmin() internally.
require \App\Helper::view('admin/announcements.php');