# Expense Router

A lightweight, dark-mode, self-hosted personal finance ledger built with native PHP, MariaDB, and Tailwind CSS. Features multi-category buckets, dynamic temporary holding account calculations, persistent scroll restoration, a three-state payment cycler (Unpaid, Paid, Skipped), and secure PIN lock protection.

## Features

- **Multi-State Status Tracking:** Cycle items seamlessly through **Unpaid**, **Paid**, or **Skipped** states.
- **Chronological Stability:** Expenses stay strictly locked in order of their calendar due day.
- **Scroll Memory Restoration:** Clicking interface elements reloads the page without losing your visual place.
- **Isolated Configurations:** Sensitive database credentials and access keys are kept completely secure inside a local `.env` block.

---

## Production Environment Setup

### 1. Prerequisites (Ubuntu/Debian Apache Stack)
Connect to your server or LXC container and update the local package manager to pull the base web server packages:

    sudo apt update
    sudo apt install apache2 mariadb-server php php-mysql libapache2-mod-php git -y

### 2. Database Provisioning
Log into MariaDB to deploy your backend schema structure:

    sudo mysql -u root

Paste these queries into your database command-line wrapper to build the isolated environment:

    CREATE DATABASE budget_tracker CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    CREATE USER 'budget_user'@'localhost' IDENTIFIED BY 'your_strong_password';
    GRANT ALL PRIVILEGES ON budget_tracker.* TO 'budget_user'@'localhost';
    FLUSH PRIVILEGES;

    USE budget_tracker;

    CREATE TABLE expenses (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        amount DECIMAL(10, 2) NOT NULL,
        category VARCHAR(100) NOT NULL DEFAULT 'General',
        route_type VARCHAR(50) NOT NULL,
        due_day INT NOT NULL DEFAULT 1,
        is_paid INT NOT NULL DEFAULT 0
    );
    EXIT;

### 3. Local Environment Isolation Configuration
Create a local tracking environment configuration template at the web server root context:

    nano /var/www/html/.env

Define your database properties and set up your private gateway passkey block:

    DB_HOST="localhost"
    DB_USER="budget_user"
    DB_PASS="your_strong_password"
    DB_NAME="budget_tracker"
    SECURITY_PIN="1234"

### 4. Apache Server Permissions Fix
Ensure the system runtime processor owns the local directory tree structure to properly execute standard session operations and input checks:

    sudo chown -R www-data:www-data /var/www/html
    sudo chmod -R 755 /var/www/html

Restart the Apache server instance to capture all systemic permissions changes:

    sudo systemctl restart apache2

---

## Deployment & Updates via Git

### First Time Setup
To push updates up to your private repository tracking lane, configure a safe path matching rules to ignore environment settings:

    cd /var/www/html
    git init
    echo ".env" > .gitignore
    git add .
    git commit -m "Initial Deployment Master Structure"
    git remote add origin https://github.com/YOUR_USERNAME/YOUR_REPO_NAME.git
    git branch -M main
    git push -u origin main

### Pulling Updates on Another Machine
To grab your source modifications on an independent node or restore your environment easily, run standard pulls directly inside your production folder structure:

    cd /var/www/html
    git pull origin main

*(Remember: When cloning or pulling onto a new container, your custom .env file must be generated locally manually since Git purposefully skips tracking it for security purposes).*
