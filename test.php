<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

echo "<h1>Тест</h1>";

// Перевірка автозавантаження
spl_autoload_register(function ($class) {
    echo "Шукаємо: " . $class . "<br>";
});

require_once 'config/database.php';
echo "Database.php завантажено<br>";

try {
    $db = Database::getInstance();
    echo "База підключена<br>";
    
    $result = $db->query("SELECT 1 as test");
    $row = $result->fetch();
    echo "Запит виконано: " . $row['test'] . "<br>";
	
	error_log("Запит виконано: " . $row['test']);
    
    echo "Все працює!";
} catch (Exception $e) {
    echo "ПОМИЛКА: " . $e->getMessage();
    echo "<pre>" . $e->getTraceAsString() . "</pre>";
}