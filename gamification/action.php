<?php
// This file is part of Moodle - http://moodle.org/
require_once('../../config.php');
require_login();
require_sesskey();

global $DB, $USER, $CFG, $SESSION;

$action = required_param('action', PARAM_ALPHAEXT);

// ═══════════════════════════════════════════════════════════
// REWARDS ROUTES
// ═══════════════════════════════════════════════════════════
if ($action === 'debug_grant_reward') {
    $rewardid = required_param('rewardid', PARAM_INT);
    \block_gamification\reward_manager::debug_grant_item($USER->id, $rewardid);
    redirect(new moodle_url('/blocks/gamification/rewards.php'), 'Debug: Item added to your backpack!', null, \core\output\notification::NOTIFY_SUCCESS);
}

if ($action === 'debug_loot_drop') {
    \block_gamification\challenge_manager::simulate_loot_drop($USER->id);
    redirect(new moodle_url('/blocks/gamification/rewards.php'));
}

if ($action === 'consume_reward') {
    $invid   = required_param('invid',  PARAM_INT);
    $do      = required_param('do',     PARAM_ALPHA);  
    // CRITICAL FIX: Must be PARAM_RAW so it doesn't strip the Vault Pass alphanumeric hashes!
    $extraid = optional_param('extraid', '', PARAM_RAW); 

    $item_check = $DB->get_record('block_gamification_rwd_usr', ['id' => $invid, 'userid' => $USER->id, 'status' => 0]);
    $reward_type = '';
    if ($item_check) {
        $rdef = $DB->get_record('block_gamification_rewards', ['id' => $item_check->rewardid]);
        $reward_type = $rdef ? $rdef->reward_type : '';
    }

    if ($reward_type === 'quiz_attempt' && $do === 'use' && empty($extraid)) {
        redirect(new moodle_url('/blocks/gamification/rewards.php'), 'Please select a quiz before using the Second Wind token.', null, \core\output\notification::NOTIFY_WARNING);
    }

    $result = \block_gamification\reward_manager::consume_item($USER->id, $invid, $do, $extraid);

    if (!$result) {
        redirect(new moodle_url('/blocks/gamification/rewards.php'), 'Could not use item. Check requirements (e.g. Frost Core slots may be full).', null, \core\output\notification::NOTIFY_ERROR);
    }

    if ($reward_type === 'vip_key' && $do === 'use') {
        $vip_courseid = (int)($item_check->target_item ?: explode(',', get_config('block_gamification', 'vip_courses'))[0]);
        if ($vip_courseid) {
            redirect(new moodle_url('/course/view.php', ['id' => $vip_courseid]), '🔑 VIP Access Granted! Welcome to the exclusive course.', null, \core\output\notification::NOTIFY_SUCCESS);
        }
    }
    redirect(new moodle_url('/blocks/gamification/rewards.php'));
}

// ═══════════════════════════════════════════════════════════
// MAP / QUEST / LEVEL CLAIMING
// ═══════════════════════════════════════════════════════════
if ($action === 'claim_quest') {
    \block_gamification\challenge_manager::claim_next_reward($USER->id);
    redirect($CFG->wwwroot . '/my/');
}

if ($action === 'claim_level_reward') {
    $level = required_param('level', PARAM_INT);
    \block_gamification\challenge_manager::claim_level_reward($USER->id, $level);
    redirect($CFG->wwwroot . '/my/');
}

if ($action === 'attendance') {
    $midnight = usergetmidnight(time());
    $already_marked = $DB->record_exists_select('block_gamification_xplog', "userid = ? AND eventname = 'daily_attendance' AND timecreated >= ?", [$USER->id, $midnight]);

    if (!$already_marked) {
        $points = 20; $now = time();
        $transaction = $DB->start_delegated_transaction();
        try {
            $log = new \stdClass(); $log->userid = $USER->id; $log->courseid = 0; $log->eventname = 'daily_attendance'; $log->points = $points; $log->timecreated = $now;
            $DB->insert_record('block_gamification_xplog', $log);

            $totalrecord = $DB->get_record('block_gamification_totals', ['userid' => $USER->id, 'courseid' => 0]);
            if ($totalrecord) {
                $totalrecord->totalxp += $points; $totalrecord->timemodified = $now; $DB->update_record('block_gamification_totals', $totalrecord);
            } else {
                $newtotal = new \stdClass(); $newtotal->userid = $USER->id; $newtotal->courseid = 0; $newtotal->totalxp = $points; $newtotal->timemodified = $now;
                $DB->insert_record('block_gamification_totals', $newtotal);
            }
            \block_gamification\streak_manager::process_activity($USER->id);
            \block_gamification\badge_manager::evaluate_user($USER->id);
            $transaction->allow_commit();

            if (!isset($SESSION->gamification_alerts)) $SESSION->gamification_alerts = [];
            $SESSION->gamification_alerts[] = ['points' => "+{$points} XP", 'task' => 'Attendance Marked!'];
            \block_gamification\challenge_manager::process_event($USER->id, 'attendance', $points, 0);

        } catch (\Exception $e) { $transaction->rollback($e); }
    }
    redirect($CFG->wwwroot . '/my/');
}

// ... Admin Routes (conclude_week, new_season, hard_reset, repair_db) remain untouched from your current file.
require_capability('moodle/site:config', context_system::instance());
if ($action === 'hard_reset') {
    $DB->delete_records('block_gamification_totals'); $DB->delete_records('block_gamification_xplog'); $DB->delete_records('block_gamification_bdg_awd');
    $DB->delete_records('block_gamification_season_wnrs'); $DB->delete_records('block_gamification_weekly_wnrs'); $DB->delete_records('block_gamification_chal_usr');
    $DB->delete_records('block_gamification_rwd_usr'); $DB->delete_records('block_gamification_buffs'); $DB->delete_records('block_gamification_lvl_rwds');
    set_config('current_season', 1, 'block_gamification');
    redirect(new moodle_url('/blocks/gamification/badges.php'), 'HARD RESET COMPLETE. All data wiped.', null, \core\output\notification::NOTIFY_WARNING);
}