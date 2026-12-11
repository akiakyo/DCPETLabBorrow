<?php
// xampp defaults, change if your mysql has a password
const DB_HOST = '127.0.0.1';
const DB_PORT = 3306;
const DB_NAME = 'labborrow_db';
const DB_USER = 'root';
const DB_PASS = '';

const APP_NAME = 'DCPET LabBorrow';
const PAGE_SIZE = 10;
// loan limits now live in the settings table, see includes/app-settings.php

date_default_timezone_set('Asia/Manila');
