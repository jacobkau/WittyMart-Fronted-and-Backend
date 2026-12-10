<?php

require_once 'config.php';

class Database {
    private static $instance = null;
    private $db;
    
    private function __construct() {
        global $db;
        $this->db = $db;
    }
    
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    public function getDB() {
        return $this->db;
    }
    
    public function getProducts($limit = null) {
        $options = ['sort' => ['created_at' => -1]];
        if ($limit) {
            $options['limit'] = (int)$limit;
        }
        $collection = $this->db->selectCollection('products');
        $cursor = $collection->find([], $options);
        
        $products = $cursor->toArray();
        foreach ($products as &$product) {
            $product['id'] = (string)$product['_id'];
        }
        return $products;
    }
    
    public function getProduct($id) {
        $collection = $this->db->selectCollection('products');
        try {
            $product = $collection->findOne(['_id' => new MongoDB\BSON\ObjectId($id)]);
            if ($product) {
                $product['id'] = (string)$product['_id'];
                return $product;
            }
            return null;
        } catch (Exception $e) {
            return null;
        }
    }
    
    public function addProduct($data) {
        $collection = $this->db->selectCollection('products');
        try {
            $result = $collection->insertOne([
                'name' => $data['name'],
                'description' => $data['description'],
                'price' => (float)$data['price'],
                'image' => $data['image'],
                'category_id' => $data['category_id'],
                'stock' => (int)$data['stock'],
                'created_at' => new MongoDB\BSON\UTCDateTime()
            ]);
            return $result->getInsertedCount() > 0;
        } catch (Exception $e) {
            return false;
        }
    }
    
    public function updateProduct($id, $data) {
        $collection = $this->db->selectCollection('products');
        try {
            $result = $collection->updateOne(
                ['_id' => new MongoDB\BSON\ObjectId($id)],
                ['$set' => [
                    'name' => $data['name'],
                    'description' => $data['description'],
                    'price' => (float)$data['price'],
                    'image' => $data['image'],
                    'category_id' => $data['category_id'],
                    'stock' => (int)$data['stock'],
                    'updated_at' => new MongoDB\BSON\UTCDateTime()
                ]]
            );
            return $result->getModifiedCount() > 0 || $result->getMatchedCount() > 0;
        } catch (Exception $e) {
            return false;
        }
    }
    
    public function deleteProduct($id) {
        $collection = $this->db->selectCollection('products');
        try {
            $result = $collection->deleteOne(['_id' => new MongoDB\BSON\ObjectId($id)]);
            return $result->getDeletedCount() > 0;
        } catch (Exception $e) {
            return false;
        }
    }
    
    public function getOrders() {
        $ordersCollection = $this->db->selectCollection('orders');
        $usersCollection = $this->db->selectCollection('users');
        
        $cursor = $ordersCollection->find([], ['sort' => ['created_at' => -1]]);
        $orders = $cursor->toArray();
        
        foreach ($orders as &$order) {
            if (isset($order['user_id'])) {
                try {
                    $user = $usersCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($order['user_id'])]);
                    $order['customer_name'] = $user ? $user['name'] : 'Unknown';
                } catch (Exception $e) {
                    $order['customer_name'] = 'Unknown';
                }
            } else {
                $order['customer_name'] = 'Guest';
            }
            $order['id'] = (string)$order['_id'];
        }
        return $orders;
    }
    
    public function getOrder($id) {
        $ordersCollection = $this->db->selectCollection('orders');
        $usersCollection = $this->db->selectCollection('users');
        
        try {
            $order = $ordersCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($id)]);
            if ($order) {
                if (isset($order['user_id'])) {
                    try {
                        $user = $usersCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($order['user_id'])]);
                        $order['customer_name'] = $user ? $user['name'] : 'Unknown';
                    } catch (Exception $e) {
                        $order['customer_name'] = 'Unknown';
                    }
                }
                $order['id'] = (string)$order['_id'];
                return $order;
            }
            return null;
        } catch (Exception $e) {
            return null;
        }
    }
    
    public function updateOrderStatus($id, $status) {
        $collection = $this->db->selectCollection('orders');
        try {
            $result = $collection->updateOne(
                ['_id' => new MongoDB\BSON\ObjectId($id)],
                ['$set' => ['status' => $status, 'updated_at' => new MongoDB\BSON\UTCDateTime()]]
            );
            return $result->getModifiedCount() > 0 || $result->getMatchedCount() > 0;
        } catch (Exception $e) {
            return false;
        }
    }
    
    public function authenticateUser($email, $password) {
        $collection = $this->db->selectCollection('users');
        try {
            $user = $collection->findOne(['email' => new MongoDB\BSON\Regex('^' . preg_quote($email) . '$', 'i')]);
            
            if ($user && password_verify($password, $user['password'])) {
                $user['id'] = (string)$user['_id'];
                return $user;
            }
            return false;
        } catch (Exception $e) {
            return false;
        }
    }
    
    public function getUsers() {
        $collection = $this->db->selectCollection('users');
        $cursor = $collection->find([], ['sort' => ['created_at' => -1]]);
        
        $users = $cursor->toArray();
        foreach ($users as &$user) {
            $user['id'] = (string)$user['_id'];
        }
        return $users;
    }
    
    public function getStats() {
        $stats = [];
        
        $productsCollection = $this->db->selectCollection('products');
        $stats['products'] = $productsCollection->countDocuments();
        
        $ordersCollection = $this->db->selectCollection('orders');
        $stats['orders'] = $ordersCollection->countDocuments();
        
        $revenuePipeline = [
            ['$match' => ['status' => ['$ne' => 'cancelled']]],
            ['$group' => ['_id' => null, 'total' => ['$sum' => '$total']]]
        ];
        $revenueResult = $ordersCollection->aggregate($revenuePipeline)->toArray();
        $stats['revenue'] = isset($revenueResult[0]) ? $revenueResult[0]['total'] : 0;
        
        $usersCollection = $this->db->selectCollection('users');
        $stats['customers'] = $usersCollection->countDocuments(['role' => 'user']);
        
        return $stats;
    }
}
?>
