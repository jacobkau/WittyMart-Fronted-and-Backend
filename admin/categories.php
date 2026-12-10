<?php
require_once __DIR__ . '/../includes/config.php';
requireAdmin();

$message     = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $name   = sanitize($_POST['name'] ?? '');
    $slug   = generateSlug($name);

    try {
        $categoriesColl = $db->selectCollection('categories');
        $productsColl   = $db->selectCollection('products');

        switch ($action) {
            case 'add':
                if ($name === '') {
                    $message     = 'Category name is required.';
                    $messageType = 'error';
                    break;
                }

                $existing = $categoriesColl->findOne([
                    '$or' => [
                        ['name' => $name],
                        ['slug' => $slug],
                    ],
                ]);
                if ($existing) {
                    $message     = 'A category with this name already exists.';
                    $messageType = 'error';
                    break;
                }

                $result = $categoriesColl->insertOne([
                    'name'       => $name,
                    'slug'       => $slug,
                    'created_at' => new MongoDB\BSON\UTCDateTime(),
                ]);

                if ($result->getInsertedCount() > 0) {
                    logActivity('add_category', 'Added category: ' . $name, $_SESSION['user_id'], $_SESSION['user_name']);
                    $message     = 'Category added successfully!';
                    $messageType = 'success';
                } else {
                    $message     = 'Failed to add category.';
                    $messageType = 'error';
                }
                break;

            case 'edit':
                $id = trim($_POST['id'] ?? '');
                if ($name === '' || $id === '') {
                    $message     = 'Category name is required.';
                    $messageType = 'error';
                    break;
                }

                $existing = $categoriesColl->findOne([
                    '$or' => [
                        ['name' => $name],
                        ['slug' => $slug],
                    ],
                    '_id' => ['$ne' => new MongoDB\BSON\ObjectId($id)],
                ]);
                if ($existing) {
                    $message     = 'Another category with this name already exists.';
                    $messageType = 'error';
                    break;
                }

                $res = $categoriesColl->updateOne(
                    ['_id' => new MongoDB\BSON\ObjectId($id)],
                    ['$set' => [
                        'name'       => $name,
                        'slug'       => $slug,
                        'updated_at' => new MongoDB\BSON\UTCDateTime(),
                    ]]
                );

                if ($res->getMatchedCount() > 0) {
                    logActivity('update_category', 'Updated category: ' . $name . ' (ID: ' . $id . ')', $_SESSION['user_id'], $_SESSION['user_name']);
                    $message     = 'Category updated successfully!';
                    $messageType = 'success';
                } else {
                    $message     = 'Failed to update category.';
                    $messageType = 'error';
                }
                break;

            case 'delete':
                $id = trim($_POST['id'] ?? '');
                if ($id === '') {
                    $message     = 'Invalid category ID.';
                    $messageType = 'error';
                    break;
                }

                $count = $productsColl->countDocuments(['category_id' => (string)$id]);
                if ($count > 0) {
                    $message     = 'Cannot delete category with products. Move products first.';
                    $messageType = 'error';
                    break;
                }

                $category = $categoriesColl->findOne(
                    ['_id' => new MongoDB\BSON\ObjectId($id)],
                    ['projection' => ['name' => 1]]
                );

                $res = $categoriesColl->deleteOne(['_id' => new MongoDB\BSON\ObjectId($id)]);

                if ($res->getDeletedCount() > 0) {
                    $catName = $category['name'] ?? 'Unknown';
                    logActivity('delete_category', 'Deleted category: ' . $catName . ' (ID: ' . $id . ')', $_SESSION['user_id'], $_SESSION['user_name']);
                    $message     = 'Category deleted successfully!';
                    $messageType = 'success';
                } else {
                    $message     = 'Failed to delete category.';
                    $messageType = 'error';
                }
                break;
        }
    } catch (Exception $e) {
        error_log('Category action error: ' . $e->getMessage());
        $message     = 'Database error: ' . $e->getMessage();
        $messageType = 'error';
    }
}

$categories = [];
try {
    $cursor = $db->selectCollection('categories')->find([], ['sort' => ['name' => 1]]);
    $productsColl = $db->selectCollection('products');

    foreach ($cursor as $doc) {
        $arr = (array)$doc;
        $arr['id'] = (string)$doc['_id'];
        $arr['product_count'] = $productsColl->countDocuments(['category_id' => $arr['id']]);

        if (isset($doc['created_at']) && $doc['created_at'] instanceof MongoDB\BSON\UTCDateTime) {
            $arr['created_at'] = $doc['created_at']->toDateTime()->format('M d, Y');
        } elseif (!empty($arr['created_at'])) {
            $t = strtotime((string)$arr['created_at']);
            $arr['created_at'] = $t ? date('M d, Y', $t) : '—';
        } else {
            $arr['created_at'] = '—';
        }

        $categories[] = $arr;
    }
} catch (Exception $e) {
    error_log('Get categories error: ' . $e->getMessage());
}

$page_title = 'Categories';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Categories - WittyMart Admin</title>
    <link rel="stylesheet" href="admin.css">
    <link rel="shortcut icon" href="images/logo.png" type="image/x-icon">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <?php include "header.php"; ?>
    <div class="admin-wrapper">
        <?php include "sidebar.php"; ?>

        <main class="admin-main">
            <header class="admin-header" style="margin-bottom:20px">
                <button class="btn-primary" onclick="openModal('addCategoryModal')">
                    <i class="fas fa-plus"></i> Add Category
                </button>
            </header>

            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?> alert-persistent">
                    <i class="fas fa-<?php echo $messageType === 'success' ? 'check-circle' : 'exclamation-circle'; ?>"></i>
                    <?php echo htmlspecialchars($message); ?>
                </div>
            <?php endif; ?>

            <div class="admin-card" style="padding:14px">
                <div class="card-body" style="padding:14px">
                    <?php if (count($categories) > 0): ?>
                        <table class="admin-table">
                            <thead>
                                <tr>
                                    <th>Name</th>
                                    <th>Slug</th>
                                    <th>Products</th>
                                    <th>Created</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($categories as $category): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($category['name']); ?></td>
                                        <td><code><?php echo htmlspecialchars($category['slug']); ?></code></td>
                                        <td>
                                            <span class="badge badge-info"><?php echo (int)$category['product_count']; ?></span>
                                        </td>
                                        <td><?php echo htmlspecialchars($category['created_at']); ?></td>
                                        <td>
                                            <div class="action-buttons" style="display:flex; gap:5px;">
                                                <button class="btn-sm btn-edit"
                                                        onclick='editCategory(<?php echo json_encode($category['id']); ?>, <?php echo json_encode($category['name'], JSON_HEX_APOS|JSON_HEX_QUOT); ?>)'
                                                        title="Edit">
                                                    <i class="fas fa-edit"></i>
                                                </button>
                                                <form method="POST" style="display:inline;" onsubmit="return confirm('Are you sure you want to delete this category?')">
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="id" value="<?php echo htmlspecialchars($category['id']); ?>">
                                                    <button type="submit" class="btn-sm btn-delete" title="Delete">
                                                        <i class="fas fa-trash"></i>
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <p class="text-muted text-center" style="padding: 40px 0;">
                            <i class="fas fa-tags" style="font-size: 48px; display: block; margin-bottom: 10px; opacity: 0.5;"></i>
                            No categories found
                        </p>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>

    <div id="addCategoryModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2><i class="fas fa-plus-circle"></i> Add Category</h2>
                <span class="close" onclick="closeModal('addCategoryModal')">&times;</span>
            </div>
            <form method="POST">
                <input type="hidden" name="action" value="add">
                <div class="form-group">
                    <label><i class="fas fa-tag"></i> Category Name</label>
                    <input type="text" name="name" required placeholder="Enter category name">
                </div>
                <button type="submit" class="btn-primary">
                    <i class="fas fa-save"></i> Add Category
                </button>
            </form>
        </div>
    </div>

    <div id="editCategoryModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2><i class="fas fa-edit"></i> Edit Category</h2>
                <span class="close" onclick="closeModal('editCategoryModal')">&times;</span>
            </div>
            <form method="POST">
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="id" id="editCategoryId">
                <div class="form-group">
                    <label><i class="fas fa-tag"></i> Category Name</label>
                    <input type="text" name="name" id="editCategoryName" required placeholder="Enter category name">
                </div>
                <button type="submit" class="btn-primary">
                    <i class="fas fa-save"></i> Update Category
                </button>
            </form>
        </div>
    </div>

    <script>
        function openModal(id) {
            document.getElementById(id).style.display = 'block';
            document.body.style.overflow = 'hidden';
        }

        function closeModal(id) {
            document.getElementById(id).style.display = 'none';
            document.body.style.overflow = 'auto';
        }

        function editCategory(id, name) {
            document.getElementById('editCategoryId').value   = id;
            document.getElementById('editCategoryName').value = name;
            openModal('editCategoryModal');
        }

        window.onclick = function(event) {
            if (event.target.classList.contains('modal')) {
                event.target.style.display = 'none';
                document.body.style.overflow = 'auto';
            }
        }

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                document.querySelectorAll('.modal').forEach(modal => {
                    modal.style.display = 'none';
                });
                document.body.style.overflow = 'auto';
            }
        });
    </script>
</body>
</html>
