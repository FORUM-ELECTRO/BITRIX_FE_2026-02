<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

global $USER;

if (!$USER->IsAdmin())
{
	return;
}

require_once dirname(__DIR__) . '/_lib/monitor.php';

echo fgmon_render('dl_crm_activities');
