<?php
// 1. ENVIRONMENT CONFIGURATION LOADER & SECURITY
session_start();

$env_file = __DIR__ . '/.env';
if (file_exists($env_file)) {
    $lines = file($env_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0) continue;
        list($name, $value) = explode('=', $line, 2);
        $_ENV[trim($name)] = trim($value, " \t\n\r\0\x0B\"'");
    }
}

$SECURITY_PIN = $_ENV['SECURITY_PIN'] ?? '1234';
$db_host = $_ENV['DB_HOST'] ?? 'localhost';
$db_user = $_ENV['DB_USER'] ?? 'root';
$db_pass = $_ENV['DB_PASS'] ?? '';
$db_name = $_ENV['DB_NAME'] ?? 'budget_tracker';

// Rate Limiting Check (Max 5 attempts, 60s cooldown)
if (!isset($_SESSION['login_attempts'])) $_SESSION['login_attempts'] = 0;
if (!isset($_SESSION['lockout_time'])) $_SESSION['lockout_time'] = 0;

$time_locked = time() - $_SESSION['lockout_time'];
$is_locked_out = ($_SESSION['login_attempts'] >= 5 && $time_locked < 60);

// Handle PIN Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'login') {
    if ($is_locked_out) {
        $login_error = "Too many failed attempts. Wait " . (60 - $time_locked) . " seconds.";
    } else {
        $entered_pin = trim($_POST['pin_input']);
        // Check both direct match and bcrypt hash support
        $is_valid = ($entered_pin === $SECURITY_PIN) || (password_verify($entered_pin, $SECURITY_PIN));
        
        if ($is_valid) {
            $_SESSION['authenticated'] = true;
            $_SESSION['login_attempts'] = 0;
            header("Location: index.php");
            exit;
        } else {
            $_SESSION['login_attempts']++;
            if ($_SESSION['login_attempts'] >= 5) {
                $_SESSION['lockout_time'] = time();
                $login_error = "Too many attempts. Locked for 60 seconds.";
            } else {
                $login_error = "Invalid PIN. " . (5 - $_SESSION['login_attempts']) . " attempts left.";
            }
        }
    }
}

// Handle Logout
if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: index.php");
    exit;
}

// Lockscreen Gate
if (!isset($_SESSION['authenticated']) || $_SESSION['authenticated'] !== true) {
    ?>
    <!DOCTYPE html>
    <html lang="en" class="dark">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Expense Router - Locked</title>
        <script src="https://cdn.tailwindcss.com"></script>
        <script>tailwind.config = { darkMode: 'class' }</script>
        <script src="https://unpkg.com/lucide@latest"></script>
    </head>
    <body class="bg-slate-900 text-slate-100 min-h-screen flex items-center justify-center font-sans antialiased p-4">
        <div class="max-w-sm w-full bg-slate-800 border border-slate-700 rounded-2xl p-6 shadow-2xl text-center">
            <div class="w-12 h-12 bg-cyan-500/10 rounded-full flex items-center justify-center text-cyan-400 mx-auto mb-4 border border-cyan-500/20">
                <i data-lucide="lock" class="w-6 h-6"></i>
            </div>
            <h1 class="text-xl font-bold tracking-tight text-slate-50">Enter Access PIN</h1>
            <p class="text-xs text-slate-400 mt-1 mb-6">Enter your security PIN to access the ledger.</p>

            <?php if (isset($login_error)): ?>
                <div class="mb-4 bg-rose-500/10 border border-rose-500/20 rounded-lg p-2.5 text-xs font-semibold text-rose-400 flex items-center gap-2 justify-center">
                    <i data-lucide="alert-circle" class="w-4 h-4"></i> <?php echo $login_error; ?>
                </div>
            <?php endif; ?>

            <form action="index.php" method="POST" class="space-y-4">
                <input type="hidden" name="action" value="login">
                <input type="password" name="pin_input" maxlength="12" required autofocus autocomplete="off" placeholder="••••"
                    <?php echo $is_locked_out ? 'disabled' : ''; ?>
                    class="w-full text-center bg-slate-900 border border-slate-700 rounded-xl px-4 py-3 text-2xl font-mono tracking-widest focus:outline-none focus:border-cyan-500 text-slate-50 transition-colors placeholder:tracking-normal placeholder:text-slate-600 disabled:opacity-50">
                
                <button type="submit" <?php echo $is_locked_out ? 'disabled' : ''; ?> class="w-full bg-gradient-to-r from-cyan-500 to-emerald-500 hover:from-cyan-600 hover:to-emerald-600 font-semibold py-2.5 rounded-xl text-sm shadow-md transition-all disabled:opacity-50">
                    Unlock Ledger
                </button>
            </form>
        </div>
        <script>lucide.createIcons();</script>
    </body>
    </html>
    <?php
    exit;
}

// 2. DATABASE CONNECTION
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}

// 3. DATABASE BACKUP EXPORT ROUTE (.sql download)
if (isset($_GET['action']) && $_GET['action'] === 'export_sql') {
    header('Content-Type: application/sql');
    header('Content-Disposition: attachment; filename="budget_backup_' . date('Y-m-d_H-i') . '.sql"');
    
    echo "-- Expense Router Database Backup\n";
    echo "-- Generated: " . date('Y-m-d H:i:s') . "\n\n";
    echo "DROP TABLE IF EXISTS `expenses`;\n";
    
    $create_stmt = $pdo->query("SHOW CREATE TABLE expenses")->fetch(PDO::FETCH_NUM);
    echo $create_stmt[1] . ";\n\n";
    
    $rows = $pdo->query("SELECT * FROM expenses")->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($rows)) {
        echo "INSERT INTO `expenses` (`id`, `name`, `amount`, `category`, `route_type`, `due_day`, `is_paid`) VALUES\n";
        $inserts = [];
        foreach ($rows as $r) {
            $inserts[] = sprintf("(%d, %s, %s, %s, %s, %d, %d)",
                $r['id'],
                $pdo->quote($r['name']),
                $r['amount'],
                $pdo->quote($r['category']),
                $pdo->quote($r['route_type']),
                $r['due_day'],
                $r['is_paid']
            );
        }
        echo implode(",\n", $inserts) . ";\n";
    }
    exit;
}

// 4. APP HELPER UTILITIES
function clamp($current, $min, $max) {
    return max($min, min($max, $current));
}

function getOrdinalSuffix($day) {
    if (!in_array(($day % 100), [11, 12, 13])) {
        switch ($day % 10) {
            case 1:  return $day . 'st';
            case 2:  return $day . 'nd';
            case 3:  return $day . 'rd';
        }
    }
    return $day . 'th';
}

// Current calendar day for urgency calculations
$today_day = (int)date('j');

// 5. HANDLE CRUD & BULK ACTIONS
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'add' || $_POST['action'] === 'update') {
        $name = trim($_POST['name']);
        $amount = floatval($_POST['amount']);
        $route_type = $_POST['route_type'];
        $due_day = clamp(intval($_POST['due_day']), 1, 31);

        if (!empty($_POST['category_input'])) {
            $category = trim($_POST['category_input']);
        } else {
            $category = trim($_POST['category_select']) ?: 'General';
        }

        if (!empty($name) && $amount > 0) {
            if ($_POST['action'] === 'add') {
                $stmt = $pdo->prepare("INSERT INTO expenses (name, amount, route_type, category, due_day, is_paid) VALUES (?, ?, ?, ?, ?, 0)");
                $stmt->execute([$name, $amount, $route_type, $category, $due_day]);
            } else if ($_POST['action'] === 'update' && isset($_POST['id'])) {
                $id = intval($_POST['id']);
                $stmt = $pdo->prepare("UPDATE expenses SET name = ?, amount = ?, route_type = ?, category = ?, due_day = ? WHERE id = ?");
                $stmt->execute([$name, $amount, $route_type, $category, $due_day, $id]);
            }
        }
        header("Location: index.php");
        exit;
    }
}

// Cycle Ledger Status: Unpaid (0) -> Paid (1) -> Skipped (2) -> Unpaid (0)
if (isset($_GET['cycle_status'])) {
    $id = intval($_GET['cycle_status']);
    $stmt = $pdo->prepare("UPDATE expenses SET is_paid = CASE WHEN is_paid = 0 THEN 1 WHEN is_paid = 1 THEN 2 ELSE 0 END WHERE id = ?");
    $stmt->execute([$id]);
    header("Location: index.php");
    exit;
}

// Bulk Action: Pay Entire Category
if (isset($_POST['action']) && $_POST['action'] === 'pay_category' && !empty($_POST['target_category'])) {
    $stmt = $pdo->prepare("UPDATE expenses SET is_paid = 1 WHERE category = ? AND is_paid = 0");
    $stmt->execute([$_POST['target_category']]);
    header("Location: index.php");
    exit;
}

// Global Reset for Next Month
if (isset($_POST['action']) && $_POST['action'] === 'reset_all') {
    $pdo->query("UPDATE expenses SET is_paid = 0");
    header("Location: index.php");
    exit;
}

// Delete Single Expense
if (isset($_GET['delete'])) {
    $id = intval($_GET['delete']);
    $stmt = $pdo->prepare("DELETE FROM expenses WHERE id = ?");
    $stmt->execute([$id]);
    header("Location: index.php");
    exit;
}

// Check for Edit Mode
$edit_mode = false;
$edit_item = null;
if (isset($_GET['edit_id'])) {
    $edit_id = intval($_GET['edit_id']);
    $stmt = $pdo->prepare("SELECT * FROM expenses WHERE id = ?");
    $stmt->execute([$edit_id]);
    $edit_item = $stmt->fetch();
    if ($edit_item) {
        $edit_mode = true;
    }
}

// 6. CALCULATIONS & DATA COMPILATION
$cat_list_stmt = $pdo->query("SELECT DISTINCT category FROM expenses ORDER BY category ASC");
$existing_categories = $cat_list_stmt->fetchAll(PDO::FETCH_COLUMN);

$raw_expenses = $pdo->query("SELECT * FROM expenses ORDER BY category ASC, due_day ASC")->fetchAll();

$categories = [];
$category_totals = [];
$category_remaining = [];
$category_paid = [];

$global_total = 0.00;
$global_remaining = 0.00;
$temp_balance = 0.00;

foreach ($raw_expenses as $exp) {
    $cat = $exp['category'];
    $categories[$cat][] = $exp;

    if (!isset($category_totals[$cat])) {
        $category_totals[$cat] = 0;
        $category_remaining[$cat] = 0;
        $category_paid[$cat] = 0;
    }

    $amt = (float)$exp['amount'];
    $category_totals[$cat] += $amt;
    $global_total += $amt;

    if ($exp['is_paid'] == 0) {
        $category_remaining[$cat] += $amt;
        $global_remaining += $amt;
        if ($exp['route_type'] === 'Hold in Temp') {
            $temp_balance += $amt;
        }
    } else {
        $category_paid[$cat] += $amt;
    }
}
?>

<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Expense Router</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>tailwind.config = { darkMode: 'class' }</script>
    <script src="https://unpkg.com/lucide@latest"></script>
</head>
<body class="bg-slate-900 text-slate-100 min-h-screen font-sans antialiased relative pb-24">

    <div class="max-w-6xl mx-auto p-4 md:p-8">
        
        <!-- TOP APP BAR -->
        <div class="flex items-center justify-between pb-6 border-b border-slate-800 mb-6">
            <div class="flex items-center gap-3">
                <div class="p-2 bg-gradient-to-tr from-cyan-500 to-emerald-500 rounded-xl text-slate-950 font-black shadow-lg shadow-cyan-500/20">
                    <i data-lucide="layers" class="w-6 h-6"></i>
                </div>
                <div>
                    <h1 class="text-2xl font-black tracking-tight text-white">Expense Router</h1>
                    <p class="text-xs text-slate-400">Self-hosted ledger • Today is day <?php echo $today_day; ?><?php echo substr(getOrdinalSuffix($today_day), -2); ?></p>
                </div>
            </div>

            <!-- Global Action Controls -->
            <div class="flex items-center gap-2 flex-wrap">
                <button onclick="toggleCalculator()" class="bg-slate-800 hover:bg-slate-700 text-slate-300 hover:text-white border border-slate-700 font-medium px-3 py-2 rounded-lg text-xs flex items-center gap-1.5 transition-colors shadow-sm" title="On-Screen Calculator">
                    <i data-lucide="calculator" class="w-3.5 h-3.5 text-cyan-400"></i>
                    <span>Calc</span>
                </button>

                <a href="index.php?action=export_sql" class="bg-slate-800 hover:bg-slate-700 text-slate-300 hover:text-white border border-slate-700 font-medium px-3 py-2 rounded-lg text-xs flex items-center gap-1.5 transition-colors shadow-sm" title="Download .SQL Database Backup">
                    <i data-lucide="download" class="w-3.5 h-3.5 text-emerald-400"></i>
                    <span>Backup</span>
                </a>

                <form action="index.php" method="POST" onsubmit="return confirm('Reset all expenses to Unpaid for the new month?');" class="inline">
                    <input type="hidden" name="action" value="reset_all">
                    <button type="submit" class="bg-slate-800 hover:bg-slate-700 text-slate-300 hover:text-white border border-slate-700 font-medium px-3 py-2 rounded-lg text-xs flex items-center gap-1.5 transition-colors shadow-sm">
                        <i data-lucide="refresh-cw" class="w-3.5 h-3.5 text-amber-400"></i>
                        <span>Reset</span>
                    </button>
                </form>

                <a href="index.php?logout=true" title="Lock App" class="bg-slate-800 hover:bg-rose-500/20 hover:text-rose-400 border border-slate-700 text-slate-400 p-2 rounded-lg text-xs transition-colors">
                    <i data-lucide="log-out" class="w-3.5 h-3.5"></i>
                </a>
            </div>
        </div>

        <!-- GLOBAL STATS OVERVIEW CARDS -->
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-8">
            <!-- 1. Temp Holding -->
            <div class="bg-slate-800/90 border border-slate-700/80 rounded-xl p-4 shadow-md flex items-center gap-4">
                <div class="p-3 bg-amber-400/10 rounded-xl text-amber-400 border border-amber-400/20">
                    <i data-lucide="wallet" class="w-5 h-5"></i>
                </div>
                <div>
                    <span class="text-[11px] text-slate-400 font-semibold tracking-wider uppercase block">Temp Holding</span>
                    <span class="text-xl font-bold font-mono text-slate-50">£<?php echo number_format($temp_balance, 2); ?></span>
                </div>
            </div>

            <!-- 2. Total Monthly Commitment -->
            <div class="bg-slate-800/90 border border-slate-700/80 rounded-xl p-4 shadow-md flex items-center gap-4">
                <div class="p-3 bg-cyan-400/10 rounded-xl text-cyan-400 border border-cyan-400/20">
                    <i data-lucide="receipt" class="w-5 h-5"></i>
                </div>
                <div>
                    <span class="text-[11px] text-slate-400 font-semibold tracking-wider uppercase block">Total Commitment</span>
                    <span class="text-xl font-bold font-mono text-slate-50">£<?php echo number_format($global_total, 2); ?></span>
                </div>
            </div>

            <!-- 3. Remaining Unpaid -->
            <div class="bg-slate-800/90 border border-slate-700/80 rounded-xl p-4 shadow-md flex items-center gap-4">
                <div class="p-3 bg-emerald-400/10 rounded-xl text-emerald-400 border border-emerald-400/20">
                    <i data-lucide="check-circle" class="w-5 h-5"></i>
                </div>
                <div>
                    <span class="text-[11px] text-slate-400 font-semibold tracking-wider uppercase block">Remaining To Pay</span>
                    <span class="text-xl font-bold font-mono <?php echo $global_remaining > 0 ? 'text-amber-400' : 'text-emerald-400'; ?>">
                        £<?php echo number_format($global_remaining, 2); ?>
                    </span>
                </div>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
            
            <!-- SMART INPUT SIDEBAR -->
            <section class="lg:col-span-1">
                <div class="bg-slate-800 border border-slate-700 rounded-xl p-6 shadow-md sticky top-6 transition-all duration-300 <?php echo $edit_mode ? 'ring-2 ring-cyan-500/50 shadow-cyan-900/20' : ''; ?>">
                    
                    <div class="flex items-center justify-between mb-4">
                        <h2 class="text-lg font-bold flex items-center gap-2">
                            <?php if ($edit_mode): ?>
                                <i data-lucide="edit-3" class="w-5 h-5 text-cyan-400"></i> Edit Expense
                            <?php else: ?>
                                <i data-lucide="plus-circle" class="w-5 h-5 text-emerald-400"></i> Log Expense
                            <?php endif; ?>
                        </h2>
                        <?php if ($edit_mode): ?>
                            <a href="index.php" class="text-xs text-slate-400 hover:text-slate-200 border border-slate-600 px-2 py-1 rounded bg-slate-900/50 transition-colors">Cancel</a>
                        <?php endif; ?>
                    </div>
                    
                    <form action="index.php" method="POST" class="space-y-4">
                        <input type="hidden" name="action" value="<?php echo $edit_mode ? 'update' : 'add'; ?>">
                        <?php if ($edit_mode): ?>
                            <input type="hidden" name="id" value="<?php echo $edit_item['id']; ?>">
                        <?php endif; ?>
                        
                        <div>
                            <label class="block text-xs font-semibold text-slate-400 mb-1 uppercase tracking-wider">Expense Name</label>
                            <input type="text" name="name" required placeholder="e.g. Council Tax" 
                                value="<?php echo $edit_mode ? htmlspecialchars($edit_item['name']) : ''; ?>"
                                class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-cyan-500 transition-colors">
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-400 mb-1 uppercase tracking-wider">Category Bucket</label>
                            <select id="cat-select" name="category_select" required class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-cyan-500 transition-colors" onchange="if(this.value==='__NEW__'){ document.getElementById('new-cat-box').classList.remove('hidden'); document.getElementById('new-cat-input').required=true; } else { document.getElementById('new-cat-box').classList.add('hidden'); document.getElementById('new-cat-input').required=false; document.getElementById('new-cat-input').value=''; }">
                                <option value="">-- Select Category --</option>
                                <?php foreach ($existing_categories as $existCat): ?>
                                    <option value="<?php echo htmlspecialchars($existCat); ?>" <?php echo ($edit_mode && $edit_item['category'] === $existCat) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($existCat); ?>
                                    </option>
                                <?php endforeach; ?>
                                <?php if (empty($existing_categories)): ?>
                                    <option value="Housing">Housing</option>
                                    <option value="Utilities">Utilities</option>
                                    <option value="Subscriptions">Subscriptions</option>
                                <?php endif; ?>
                                <option value="__NEW__" class="text-cyan-400 font-bold">+ Add New Custom Category...</option>
                            </select>
                        </div>

                        <div id="new-cat-box" class="hidden">
                            <label class="block text-[10px] font-semibold text-cyan-400 mb-1 uppercase tracking-wider">New Category Name</label>
                            <input type="text" id="new-cat-input" name="category_input" placeholder="Type new category..." 
                                class="w-full bg-slate-900 border border-cyan-600 rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-cyan-500 transition-colors">
                        </div>

                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-semibold text-slate-400 mb-1 uppercase tracking-wider">Amount (£)</label>
                                <input type="number" step="0.01" name="amount" required placeholder="0.00" 
                                    value="<?php echo $edit_mode ? floatval($edit_item['amount']) : ''; ?>"
                                    class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-cyan-500 transition-colors">
                            </div>
                            <div>
                                <label class="block text-xs font-semibold text-slate-400 mb-1 uppercase tracking-wider">Due Day (1-31)</label>
                                <input type="number" name="due_day" min="1" max="31" required 
                                    value="<?php echo $edit_mode ? intval($edit_item['due_day']) : '1'; ?>"
                                    class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-cyan-500 transition-colors">
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-400 mb-1 uppercase tracking-wider">Route Treatment</label>
                            <select name="route_type" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-cyan-500 transition-colors">
                                <option value="Hold in Temp" <?php echo ($edit_mode && $edit_item['route_type'] === 'Hold in Temp') ? 'selected' : ''; ?>>Move to Temp Account First</option>
                                <option value="Pay Immediately" <?php echo ($edit_mode && $edit_item['route_type'] === 'Pay Immediately') ? 'selected' : ''; ?>>Pay Straight Away</option>
                            </select>
                        </div>

                        <button type="submit" class="w-full bg-gradient-to-r <?php echo $edit_mode ? 'from-cyan-500 to-blue-600 hover:from-cyan-600 hover:to-blue-700' : 'from-cyan-500 to-emerald-500 hover:from-cyan-600 hover:to-emerald-600'; ?> font-semibold py-2.5 rounded-lg text-sm shadow-md transition-all mt-2">
                            <?php echo $edit_mode ? 'Save Changes' : 'Add to Ledger'; ?>
                        </button>
                    </form>
                </div>
            </section>

            <!-- CATEGORIZED LEDGER TABLES -->
            <main class="lg:col-span-2 space-y-6">
                <?php if (empty($categories)): ?>
                    <div class="bg-slate-800 border border-slate-700 rounded-xl p-12 text-center text-slate-500">
                        <i data-lucide="inbox" class="w-12 h-12 mx-auto mb-3 opacity-40"></i>
                        <p class="text-sm">Ledger is completely empty. Define categories and items above.</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($categories as $catName => $items): 
                        $total_cat = $category_totals[$catName];
                        $paid_cat = $category_paid[$catName];
                        $pct_paid = $total_cat > 0 ? round(($paid_cat / $total_cat) * 100) : 0;
                    ?>
                        <div class="bg-slate-800 border border-slate-700 rounded-xl overflow-hidden shadow-md">
                            
                            <!-- Category Header -->
                            <div class="p-4 border-b border-slate-700 bg-slate-900/40">
                                <div class="flex flex-wrap justify-between items-center gap-3">
                                    <div class="flex items-center gap-2">
                                        <h3 class="text-sm font-bold uppercase tracking-wider text-cyan-400 flex items-center gap-2">
                                            <i data-lucide="folder" class="w-4 h-4"></i>
                                            <?php echo htmlspecialchars($catName); ?>
                                        </h3>
                                        <span class="text-[10px] font-mono bg-slate-900 text-slate-400 px-2 py-0.5 rounded border border-slate-700">
                                            <?php echo count($items); ?>
                                        </span>
                                    </div>
                                    
                                    <div class="flex items-center gap-2">
                                        <!-- Category Summary Pill -->
                                        <div class="flex items-center text-xs font-mono bg-slate-900/90 border border-slate-700/60 rounded-md overflow-hidden">
                                            <span class="px-2 py-0.5 text-slate-400 border-r border-slate-700/60">
                                                Total: <strong class="text-slate-200">£<?php echo number_format($total_cat, 2); ?></strong>
                                            </span>
                                            <span class="px-2 py-0.5 <?php echo $category_remaining[$catName] > 0 ? 'text-amber-400' : 'text-emerald-400'; ?>">
                                                Left: <strong>£<?php echo number_format($category_remaining[$catName], 2); ?></strong>
                                            </span>
                                        </div>

                                        <!-- Quick Pay All Category Button -->
                                        <?php if ($category_remaining[$catName] > 0): ?>
                                            <form action="index.php" method="POST" onsubmit="return confirm('Mark all items in <?php echo htmlspecialchars($catName); ?> as Paid?');" class="inline">
                                                <input type="hidden" name="action" value="pay_category">
                                                <input type="hidden" name="target_category" value="<?php echo htmlspecialchars($catName); ?>">
                                                <button type="submit" title="Pay All in this category" class="bg-emerald-500/10 hover:bg-emerald-500/20 border border-emerald-500/30 text-emerald-400 p-1.5 rounded text-xs transition-colors flex items-center gap-1">
                                                    <i data-lucide="check-check" class="w-3.5 h-3.5"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <!-- Category Progress Bar -->
                                <div class="mt-3 flex items-center gap-2">
                                    <div class="w-full bg-slate-900 rounded-full h-1.5 overflow-hidden">
                                        <div class="bg-gradient-to-r from-cyan-500 to-emerald-400 h-1.5 rounded-full transition-all duration-500" style="width: <?php echo $pct_paid; ?>%"></div>
                                    </div>
                                    <span class="text-[10px] font-mono text-slate-400 font-semibold w-8 text-right"><?php echo $pct_paid; ?>%</span>
                                </div>
                            </div>

                            <div class="overflow-x-auto">
                                <table class="w-full text-left border-collapse">
                                    <thead>
                                        <tr class="bg-slate-900/20 text-slate-400 text-[11px] font-bold uppercase border-b border-slate-700/60 tracking-wider">
                                            <th class="py-2.5 px-4 w-24 text-center">Status</th>
                                            <th class="py-2.5 px-4">Expense</th>
                                            <th class="py-2.5 px-4 text-right">Amount</th>
                                            <th class="py-2.5 px-4 text-center">Treatment</th>
                                            <th class="py-2.5 px-4 text-center w-28">Due Day</th>
                                            <th class="py-2.5 px-4 text-right w-20">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-700/40">
                                        <?php foreach ($items as $item): 
                                            $currently_editing = ($edit_mode && $edit_item['id'] == $item['id']);
                                            $is_unpaid = ($item['is_paid'] == 0);
                                            
                                            // Urgency calculation
                                            $due = (int)$item['due_day'];
                                            $diff = $due - $today_day;
                                            $is_overdue = ($is_unpaid && $diff < 0);
                                            $is_due_soon = ($is_unpaid && $diff >= 0 && $diff <= 3);

                                            $row_class = 'hover:bg-slate-700/10 transition-colors ';
                                            if ($item['is_paid'] == 1) $row_class .= 'opacity-30 line-through';
                                            if ($item['is_paid'] == 2) $row_class .= 'opacity-30 italic border-l-2 border-amber-500/40';
                                            if ($currently_editing) $row_class .= ' bg-cyan-500/10 font-semibold';
                                        ?>
                                            <tr class="<?php echo $row_class; ?>">
                                                <td class="py-3 px-4 text-center">
                                                    <a href="index.php?cycle_status=<?php echo $item['id']; ?>" class="inline-flex items-center px-2 py-1 rounded text-[10px] font-bold tracking-wide uppercase shadow-sm transition-all border w-20 justify-center">
                                                        <?php if ($item['is_paid'] == 0): ?>
                                                            <span class="text-rose-400 bg-rose-500/5 border-rose-500/20">Unpaid</span>
                                                        <?php elseif ($item['is_paid'] == 1): ?>
                                                            <span class="text-emerald-400 bg-emerald-500/5 border-emerald-500/20">Paid</span>
                                                        <?php else: ?>
                                                            <span class="text-amber-400 bg-amber-500/5 border-amber-500/20">Skipped</span>
                                                        <?php endif; ?>
                                                    </a>
                                                </td>

                                                <td class="py-3 px-4 font-medium text-slate-200 text-sm">
                                                    <?php echo htmlspecialchars($item['name']); ?>
                                                    <?php if ($item['is_paid'] == 2): ?>
                                                        <span class="text-[10px] text-amber-500 font-normal normal-case ml-1 font-sans">(Skipped)</span>
                                                    <?php endif; ?>
                                                </td>

                                                <td class="py-3 px-4 text-right font-mono font-bold text-sm text-slate-100">
                                                    £<?php echo number_format($item['amount'], 2); ?>
                                                </td>

                                                <td class="py-3 px-4 text-center text-[11px]">
                                                    <?php if ($item['route_type'] === 'Hold in Temp'): ?>
                                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full font-semibold bg-amber-400/10 text-amber-400 border border-amber-400/10">Temp Account</span>
                                                    <?php else: ?>
                                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full font-semibold bg-cyan-400/10 text-cyan-400 border border-cyan-400/10">Instant Pay</span>
                                                    <?php endif; ?>
                                                </td>

                                                <!-- Due Day with Dynamic Urgency Alerts -->
                                                <td class="py-3 px-4 text-center">
                                                    <?php if ($is_overdue): ?>
                                                        <span class="inline-flex items-center gap-1 font-mono text-xs font-bold text-rose-400 bg-rose-500/10 border border-rose-500/30 px-2 py-0.5 rounded-md" title="Overdue!">
                                                            <i data-lucide="alert-circle" class="w-3 h-3"></i>
                                                            <?php echo getOrdinalSuffix($item['due_day']); ?>
                                                        </span>
                                                    <?php elseif ($is_due_soon): ?>
                                                        <span class="inline-flex items-center gap-1 font-mono text-xs font-bold text-amber-400 bg-amber-500/10 border border-amber-500/30 px-2 py-0.5 rounded-md" title="Due in <?php echo $diff; ?> day(s)">
                                                            <i data-lucide="clock" class="w-3 h-3"></i>
                                                            <?php echo getOrdinalSuffix($item['due_day']); ?>
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="font-mono text-sm text-slate-400">
                                                            <?php echo getOrdinalSuffix($item['due_day']); ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </td>

                                                <!-- Edit & Delete Row Actions -->
                                                <td class="py-3 px-4 text-right space-x-1 whitespace-nowrap">
                                                    <a href="index.php?edit_id=<?php echo $item['id']; ?>" class="text-slate-500 hover:text-cyan-400 p-1 rounded inline-block transition-colors">
                                                        <i data-lucide="edit-2" class="w-3.5 h-3.5"></i>
                                                    </a>
                                                    <a href="index.php?delete=<?php echo $item['id']; ?>" onclick="return confirm('Remove entry?')" class="text-slate-600 hover:text-rose-400 p-1 rounded inline-block transition-colors">
                                                        <i data-lucide="trash-2" class="w-3.5 h-3.5"></i>
                                                    </a>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </main>
        </div>
    </div>

    <!-- FLOATING ON-SCREEN CALCULATOR -->
    <div id="calculator-widget" class="fixed bottom-6 right-6 w-64 bg-slate-800 border border-slate-700 rounded-2xl shadow-2xl p-4 hidden z-50 transition-all">
        <div class="flex items-center justify-between mb-3 border-b border-slate-700/60 pb-2">
            <span class="text-xs font-bold text-slate-300 uppercase tracking-wider flex items-center gap-1.5">
                <i data-lucide="calculator" class="w-3.5 h-3.5 text-cyan-400"></i> Calculator
            </span>
            <button onclick="toggleCalculator()" class="text-slate-400 hover:text-slate-200">
                <i data-lucide="x" class="w-4 h-4"></i>
            </button>
        </div>

        <div class="bg-slate-900 border border-slate-700 rounded-xl p-3 text-right mb-3">
            <div id="calc-expression" class="text-[10px] font-mono text-slate-500 h-4 overflow-hidden"></div>
            <div id="calc-display" class="text-xl font-mono font-bold text-emerald-400 truncate">0</div>
        </div>

        <div class="grid grid-cols-4 gap-1.5 text-sm font-semibold">
            <button onclick="calcClear()" class="bg-slate-700 hover:bg-slate-600 text-rose-400 p-2.5 rounded-lg transition-colors col-span-2">C</button>
            <button onclick="calcDelete()" class="bg-slate-700 hover:bg-slate-600 text-amber-400 p-2.5 rounded-lg transition-colors">DEL</button>
            <button onclick="calcOp('/')" class="bg-slate-700 hover:bg-slate-600 text-cyan-400 p-2.5 rounded-lg transition-colors">÷</button>

            <button onclick="calcNum('7')" class="bg-slate-900 hover:bg-slate-700/80 text-slate-200 p-2.5 rounded-lg transition-colors">7</button>
            <button onclick="calcNum('8')" class="bg-slate-900 hover:bg-slate-700/80 text-slate-200 p-2.5 rounded-lg transition-colors">8</button>
            <button onclick="calcNum('9')" class="bg-slate-900 hover:bg-slate-700/80 text-slate-200 p-2.5 rounded-lg transition-colors">9</button>
            <button onclick="calcOp('*')" class="bg-slate-700 hover:bg-slate-600 text-cyan-400 p-2.5 rounded-lg transition-colors">×</button>

            <button onclick="calcNum('4')" class="bg-slate-900 hover:bg-slate-700/80 text-slate-200 p-2.5 rounded-lg transition-colors">4</button>
            <button onclick="calcNum('5')" class="bg-slate-900 hover:bg-slate-700/80 text-slate-200 p-2.5 rounded-lg transition-colors">5</button>
            <button onclick="calcNum('6')" class="bg-slate-900 hover:bg-slate-700/80 text-slate-200 p-2.5 rounded-lg transition-colors">6</button>
            <button onclick="calcOp('-')" class="bg-slate-700 hover:bg-slate-600 text-cyan-400 p-2.5 rounded-lg transition-colors">-</button>

            <button onclick="calcNum('1')" class="bg-slate-900 hover:bg-slate-700/80 text-slate-200 p-2.5 rounded-lg transition-colors">1</button>
            <button onclick="calcNum('2')" class="bg-slate-900 hover:bg-slate-700/80 text-slate-200 p-2.5 rounded-lg transition-colors">2</button>
            <button onclick="calcNum('3')" class="bg-slate-900 hover:bg-slate-700/80 text-slate-200 p-2.5 rounded-lg transition-colors">3</button>
            <button onclick="calcOp('+')" class="bg-slate-700 hover:bg-slate-600 text-cyan-400 p-2.5 rounded-lg transition-colors">+</button>

            <button onclick="calcNum('0')" class="bg-slate-900 hover:bg-slate-700/80 text-slate-200 p-2.5 rounded-lg transition-colors col-span-2">0</button>
            <button onclick="calcNum('.')" class="bg-slate-900 hover:bg-slate-700/80 text-slate-200 p-2.5 rounded-lg transition-colors">.</button>
            <button onclick="calcEquals()" class="bg-gradient-to-r from-cyan-500 to-emerald-500 hover:from-cyan-600 hover:to-emerald-600 text-white p-2.5 rounded-lg transition-all font-bold">=</button>
        </div>
    </div>

    <!-- Scripts -->
    <script>
        lucide.createIcons();

        // Scroll Position Memory
        window.addEventListener("beforeunload", function () {
            sessionStorage.setItem("budget_scroll_pos", window.scrollY);
        });

        document.addEventListener("DOMContentLoaded", function () {
            const scrollPos = sessionStorage.getItem("budget_scroll_pos");
            if (scrollPos) {
                window.scrollTo(0, parseInt(scrollPos));
                sessionStorage.removeItem("budget_scroll_pos");
            }

            if (localStorage.getItem("calc_open") === "true") {
                document.getElementById("calculator-widget").classList.remove("hidden");
            }
        });

        // Calculator Logic
        let calcCurrent = '0';
        let calcExpr = '';
        let resetNext = false;

        function toggleCalculator() {
            const widget = document.getElementById("calculator-widget");
            widget.classList.toggle("hidden");
            localStorage.setItem("calc_open", !widget.classList.contains("hidden") ? "true" : "false");
        }

        function updateCalcDisplay() {
            document.getElementById("calc-display").innerText = calcCurrent;
            document.getElementById("calc-expression").innerText = calcExpr;
        }

        function calcNum(num) {
            if (resetNext) { calcCurrent = '0'; resetNext = false; }
            if (num === '.' && calcCurrent.includes('.')) return;
            calcCurrent = (calcCurrent === '0' && num !== '.') ? num : calcCurrent + num;
            updateCalcDisplay();
        }

        function calcOp(op) {
            if (resetNext) resetNext = false;
            calcExpr += ' ' + calcCurrent + ' ' + op;
            calcCurrent = '0';
            updateCalcDisplay();
        }

        function calcClear() {
            calcCurrent = '0';
            calcExpr = '';
            resetNext = false;
            updateCalcDisplay();
        }

        function calcDelete() {
            if (resetNext) { calcClear(); return; }
            calcCurrent = calcCurrent.length > 1 ? calcCurrent.slice(0, -1) : '0';
            updateCalcDisplay();
        }

        function calcEquals() {
            if (!calcExpr) return;
            let fullExpr = calcExpr + ' ' + calcCurrent;
            try {
                let sanitized = fullExpr.replace(/[^\d\+\-\*\/\.]/g, '');
                let result = Function('"use strict"; return (' + sanitized + ')')();
                calcExpr = fullExpr + ' =';
                calcCurrent = String(Number(result.toFixed(2)));
                resetNext = true;
            } catch (e) {
                calcCurrent = 'Error';
                resetNext = true;
            }
            updateCalcDisplay();
        }
    </script>
</body>
</html>
