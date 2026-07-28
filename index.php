<?php
// 1. ENVIRONMENT CONFIGURATION LOADER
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

// Map variables from Environment Locker
$SECURITY_PIN = $_ENV['SECURITY_PIN'] ?? '1234';
$db_host = $_ENV['DB_HOST'] ?? 'localhost';
$db_user = $_ENV['DB_USER'] ?? 'root';
$db_pass = $_ENV['DB_PASS'] ?? '';
$db_name = $_ENV['DB_NAME'] ?? 'budget_tracker';

// Handle PIN Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'login') {
    $entered_pin = trim($_POST['pin_input']);
    if ($entered_pin === $SECURITY_PIN) {
        $_SESSION['authenticated'] = true;
        header("Location: index.php");
        exit;
    } else {
        $login_error = "Invalid security PIN.";
    }
}

// Handle Logout Action
if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: index.php");
    exit;
}

// If user is not authenticated, hijack the page and render the lock screen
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
            <p class="text-xs text-slate-400 mt-1 mb-6">This app is locked to protect your financial ledger.</p>

            <?php if (isset($login_error)): ?>
                <div class="mb-4 bg-rose-500/10 border border-rose-500/20 rounded-lg p-2.5 text-xs font-semibold text-rose-400 flex items-center gap-2 justify-center">
                    <i data-lucide="alert-circle" class="w-4 h-4"></i> <?php echo $login_error; ?>
                </div>
            <?php endif; ?>

            <form action="index.php" method="POST" class="space-y-4">
                <input type="hidden" name="action" value="login">
                <input type="password" name="pin_input" maxlength="8" required autofocus autocomplete="off" placeholder="••••"
                    class="w-full text-center bg-slate-900 border border-slate-700 rounded-xl px-4 py-3 text-2xl font-mono tracking-widest focus:outline-none focus:border-cyan-500 text-slate-50 transition-colors placeholder:tracking-normal placeholder:text-slate-600">
                
                <button type="submit" class="w-full bg-gradient-to-r from-cyan-500 to-emerald-500 hover:from-cyan-600 hover:to-emerald-600 font-semibold py-2.5 rounded-xl text-sm shadow-md transition-all">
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

// 2. DATABASE CONFIGURATION
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}

// 3. APP HELPER UTILITIES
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

// 4. HANDLE APP ACTIONS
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

if (isset($_GET['cycle_status'])) {
    $id = intval($_GET['cycle_status']);
    $stmt = $pdo->prepare("UPDATE expenses SET is_paid = CASE WHEN is_paid = 0 THEN 1 WHEN is_paid = 1 THEN 2 ELSE 0 END WHERE id = ?");
    $stmt->execute([$id]);
    header("Location: index.php");
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'reset_all') {
    $pdo->query("UPDATE expenses SET is_paid = 0");
    header("Location: index.php");
    exit;
}

if (isset($_GET['delete'])) {
    $id = intval($_GET['delete']);
    $stmt = $pdo->prepare("DELETE FROM expenses WHERE id = ?");
    $stmt->execute([$id]);
    header("Location: index.php");
    exit;
}

// 5. CHECK FOR EDIT MODE ACTIVE STATE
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

// 6. FETCH CALCULATIONS & DATA
$balance_stmt = $pdo->query("SELECT SUM(amount) AS temp_total FROM expenses WHERE route_type = 'Hold in Temp' AND is_paid = 0");
$temp_balance = $balance_stmt->fetch()['temp_total'] ?? 0.00;

$cat_list_stmt = $pdo->query("SELECT DISTINCT category FROM expenses ORDER BY category ASC");
$existing_categories = $cat_list_stmt->fetchAll(PDO::FETCH_COLUMN);

$raw_expenses = $pdo->query("SELECT * FROM expenses ORDER BY category ASC, due_day ASC")->fetchAll();

$categories = [];
$category_totals = [];

foreach ($raw_expenses as $exp) {
    $categories[$exp['category']][] = $exp;
    if (!isset($category_totals[$exp['category']])) {
        $category_totals[$exp['category']] = 0;
    }
    $category_totals[$exp['category']] += $exp['amount'];
}
?>

<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Personal Budget App</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>tailwind.config = { darkMode: 'class' }</script>
    <script src="https://unpkg.com/lucide@latest"></script>
</head>
<body class="bg-slate-900 text-slate-100 min-h-screen font-sans antialiased">

    <div class="max-w-5xl mx-auto p-4 md:p-8">
        
        <!-- HEADER & LIVE BALANCES -->
        <header class="mb-8 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div>
                <div class="flex items-center gap-3">
                    <h1 class="text-3xl font-extrabold tracking-tight bg-gradient-to-r from-emerald-400 to-cyan-400 bg-clip-text text-transparent">Expense Router</h1>
                    <a href="index.php?logout=true" title="Lock App" class="text-slate-500 hover:text-rose-400 transition-colors mt-1">
                        <i data-lucide="log-out" class="w-4 h-4"></i>
                    </a>
                </div>
                <p class="text-slate-400 text-sm mt-1">Multi-category self-hosted planner</p>
            </div>
            
            <div class="flex items-center gap-4">
                <form action="index.php" method="POST" onsubmit="return confirm('Reset all payments to Unpaid for the new month?');">
                    <input type="hidden" name="action" value="reset_all">
                    <button type="submit" class="bg-slate-800 hover:bg-slate-700 text-slate-300 hover:text-white border border-slate-700 font-medium px-4 py-2.5 rounded-lg text-sm flex items-center gap-2 transition-colors shadow-md">
                        <i data-lucide="refresh-cw" class="w-4 h-4"></i>
                        Reset Month
                    </button>
                </form>

                <div class="bg-slate-800/80 border border-slate-700 rounded-xl p-4 shadow-xl flex items-center gap-4 min-w-[240px]">
                    <div class="p-2.5 bg-emerald-500/10 rounded-lg text-emerald-400">
                        <i data-lucide="wallet" class="w-5 h-5"></i>
                    </div>
                    <div>
                        <span class="text-[10px] text-slate-400 block font-semibold tracking-wide uppercase">Temp Holding Balance</span>
                        <span class="text-xl font-bold text-slate-50">£<?php echo number_format($temp_balance, 2); ?></span>
                    </div>
                </div>
            </div>
        </header>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
            
            <!-- SMART INPUT SIDEBAR -->
            <section class="lg:col-span-1">
                <div class="bg-slate-800 border border-slate-700 rounded-xl p-6 shadow-md sticky top-6 transition-all duration-300 <?php echo $edit_mode ? 'ring-2 ring-cyan-500/50 shadow-cyan-900/20' : ''; ?>">
                    
                    <div class="flex items-center justify-between mb-4">
                        <h2 class="text-xl font-bold flex items-center gap-2">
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
                    <?php foreach ($categories as $catName => $items): ?>
                        <div class="bg-slate-800 border border-slate-700 rounded-xl overflow-hidden shadow-md">
                            <div class="p-4 border-b border-slate-700 flex justify-between items-center bg-slate-900/30">
                                <h3 class="text-sm font-bold uppercase tracking-wider text-cyan-400 flex items-center gap-2">
                                    <i data-lucide="folder" class="w-4 h-4"></i>
                                    <?php echo htmlspecialchars($catName); ?>
                                </h3>
                                
                                <div class="flex items-center gap-2">
                                    <span class="text-xs font-mono font-bold bg-slate-900/80 text-emerald-400 border border-slate-700/60 px-2.5 py-0.5 rounded-md shadow-inner">
                                        £<?php echo number_format($category_totals[$catName], 2); ?>
                                    </span>
                                    <span class="text-xs font-mono bg-slate-900 text-slate-400 px-2 py-0.5 rounded border border-slate-700">
                                        <?php echo count($items); ?> entries
                                    </span>
                                </div>
                            </div>

                            <div class="overflow-x-auto">
                                <table class="w-full text-left border-collapse">
                                    <thead>
                                        <tr class="bg-slate-900/10 text-slate-400 text-[11px] font-bold uppercase border-b border-slate-700/60 tracking-wider">
                                            <th class="py-2.5 px-4 w-24 text-center">Status</th>
                                            <th class="py-2.5 px-4">Expense</th>
                                            <th class="py-2.5 px-4 text-right">Amount</th>
                                            <th class="py-2.5 px-4 text-center">Treatment</th>
                                            <th class="py-2.5 px-4 text-center w-24">Due Day</th>
                                            <th class="py-2.5 px-4 text-right w-20">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-700/40">
                                        <?php foreach ($items as $item): 
                                            $currently_editing = ($edit_mode && $edit_item['id'] == $item['id']);
                                            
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
                                                        <span class="text-[10px] text-amber-500 font-normal normal-case ml-1 font-sans">(Skipped this cycle)</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="py-3 px-4 text-right font-mono font-bold text-sm text-slate-100">£<?php echo number_format($item['amount'], 2); ?></td>
                                                <td class="py-3 px-4 text-center text-[11px]">
                                                    <?php if ($item['route_type'] === 'Hold in Temp'): ?>
                                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full font-semibold bg-amber-400/10 text-amber-400 border border-amber-400/10">Temp Account</span>
                                                    <?php else: ?>
                                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full font-semibold bg-cyan-400/10 text-cyan-400 border border-cyan-400/10">Instant Pay</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="py-3 px-4 text-center font-mono text-sm text-slate-300">
                                                    <?php echo getOrdinalSuffix($item['due_day']); ?>
                                                </td>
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

    <script>
        lucide.createIcons();
        window.addEventListener("beforeunload", function () {
            sessionStorage.setItem("budget_scroll_pos", window.scrollY);
        });
        document.addEventListener("DOMContentLoaded", function () {
            const scrollPos = sessionStorage.getItem("budget_scroll_pos");
            if (scrollPos) {
                window.scrollTo(0, parseInt(scrollPos));
                sessionStorage.removeItem("budget_scroll_pos");
            }
        });
    </script>
</body>
</html>
