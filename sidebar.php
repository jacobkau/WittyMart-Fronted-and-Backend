<?php
if (!isset($db)) {
    require_once __DIR__ . '/includes/config.php';
}

if (!function_exists('categoryToSlug')) {
    function categoryToSlug($name) {
        $slug = strtolower($name);
        $slug = preg_replace('/\s*&\s*/', '-', $slug);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
        return trim($slug, '-');
    }
}

$sidebarCategories = [];
try {
    $categoriesColl = $db->selectCollection('categories');
    $cursor = $categoriesColl->find([], ['sort' => ['name' => 1]]);
    foreach ($cursor as $cat) {
        $sidebarCategories[] = [
            'id'   => (string)$cat['_id'],
            'name' => $cat['name'],
            'slug' => categoryToSlug($cat['name'])
        ];
    }
} catch (Exception $e) {
    error_log('Sidebar categories error: ' . $e->getMessage());
}

if (!function_exists('getCategoryIcon')) {
    function getCategoryIcon($name) {
        $name = strtolower($name);
        if (strpos($name, 'electronic') !== false) return 'fa-mobile-alt';
        if (strpos($name, 'fashion') !== false)    return 'fa-tshirt';
        if (strpos($name, 'home') !== false)       return 'fa-home';
        if (strpos($name, 'beauty') !== false)     return 'fa-spa';
        if (strpos($name, 'health') !== false)     return 'fa-heartbeat';
        if (strpos($name, 'sport') !== false)      return 'fa-running';
        if (strpos($name, 'toy') !== false)        return 'fa-gamepad';
        if (strpos($name, 'hobbi') !== false)      return 'fa-palette';
        if (strpos($name, 'book') !== false)       return 'fa-book';
        if (strpos($name, 'station') !== false)    return 'fa-pen';
        if (strpos($name, 'auto') !== false)       return 'fa-car';
        if (strpos($name, 'grocer') !== false)     return 'fa-shopping-basket';
        if (strpos($name, 'pet') !== false)        return 'fa-paw';
        if (strpos($name, 'jewel') !== false)      return 'fa-gem';
        if (strpos($name, 'baby') !== false)       return 'fa-baby';
        if (strpos($name, 'garden') !== false)     return 'fa-seedling';
        if (strpos($name, 'tool') !== false)       return 'fa-tools';
        if (strpos($name, 'office') !== false)     return 'fa-briefcase';
        if (strpos($name, 'music') !== false)      return 'fa-music';
        if (strpos($name, 'art') !== false)        return 'fa-paint-brush';
        if (strpos($name, 'footwear') !== false)   return 'fa-shoe-prints';
        if (strpos($name, 'bag') !== false)        return 'fa-shopping-bag';
        if (strpos($name, 'watch') !== false)      return 'fa-clock';
        if (strpos($name, 'phone') !== false)      return 'fa-phone';
        return 'fa-tag';
    }
}
?>

<div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>

<div class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <h2><i class="fas fa-th-list" style="color:#05573c;"></i> Categories</h2>
        <button class="sidebar-close" onclick="toggleSidebar()">&times;</button>
    </div>
    <ul>
        <li><a href="breadcrumbs.php#deals"><i class="fas fa-fire"></i> Hot Deals</a></li>
        
        <?php foreach ($sidebarCategories as $cat): ?>
            <li>
                <a href="breadcrumbs.php#<?php echo htmlspecialchars($cat['slug']); ?>">
                    <i class="fas <?php echo getCategoryIcon($cat['name']); ?>"></i> 
                    <?php echo htmlspecialchars($cat['name']); ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
