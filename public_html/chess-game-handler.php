<?php
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    $appRoot = is_dir(__DIR__ . '/../shared')
        ? __DIR__ . '/../shared'
        : (is_dir(__DIR__ . '/shared') ? __DIR__ . '/shared' : dirname(__DIR__) . '/shared');
    define('APP_ROOT', $appRoot);
}

if (!file_exists(APP_ROOT . '/config/constants.php') || !file_exists(APP_ROOT . '/src/autoload.php')) {
    http_response_code(503);
    if (file_exists(__DIR__ . '/maintenance.html')) {
        readfile(__DIR__ . '/maintenance.html');
    } else {
        echo 'Maintenance Break. Please check back shortly.';
    }
    exit;
}

require_once APP_ROOT . '/config/constants.php';
require_once APP_ROOT . '/src/autoload.php';

use App\Session;
use App\Auth;
use App\Helper;
use App\Chess\ChessRating;
use App\Chess\ChessGame;

Session::start();
Auth::requireLogin();

header('Content-Type: application/json');

$user = Auth::user();
$userId = (int)$user['id'];
$schoolId = !empty($user['school_id']) ? (int)$user['school_id'] : null;

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Session::verifyCsrf($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
    Helper::json(['success' => false, 'error' => 'Invalid security token.'], 403);
}

$action = $_POST['action'] ?? '';

try {
    $playerColor = strtolower(trim($_POST['player_color'] ?? 'white'));

    switch ($action) {
        case 'start_calibration':
            $rating = ChessRating::getOrCreate($userId, $schoolId);
            if (!empty($rating['calibration_completed']) || (int)($rating['calibration_matches_played'] ?? 0) >= 5) {
                Helper::json(['success' => false, 'error' => 'Calibration already completed.'], 400);
            }
            $matchNum = min(5, (int)$rating['calibration_matches_played'] + 1);
            $botInfo = ChessRating::CALIBRATION_BOTS[$matchNum];

            $isBlack = ($playerColor === 'black');
            $game = ChessGame::createGame([
                'white_user_id'     => $isBlack ? null : $userId,
                'black_user_id'     => $isBlack ? $userId : null,
                'school_id'         => $schoolId,
                'game_type'         => 'calibration',
                'bot_difficulty'    => $botInfo['bot_level'],
                'bot_rating_target' => $botInfo['target_rating'],
                'white_rating'      => $isBlack ? $botInfo['target_rating'] : (int)$rating['current_rating'],
                'black_rating'      => $isBlack ? (int)$rating['current_rating'] : $botInfo['target_rating'],
            ]);

            Helper::json([
                'success'   => true,
                'game'      => $game,
                'match_num' => $matchNum,
                'bot_info'  => $botInfo,
            ]);
            break;

        case 'start_bot':
            $botKey = trim((string)($_POST['bot_key'] ?? ''));
            if ($botKey !== '' && isset(ChessRating::BOT_PROFILES[$botKey])) {
                $targetRating = (int)ChessRating::BOT_PROFILES[$botKey]['rating'];
                $botLevel = (int)(ChessRating::BOT_PROFILES[$botKey]['bot_level'] ?? 2);
            } else {
                $targetRating = max(100, min(2800, (int)($_POST['target_rating'] ?? 600)));
                $botLevel = max(1, min(10, (int)($_POST['bot_level'] ?? 2)));
            }
            $rating = ChessRating::getOrCreate($userId, $schoolId);

            $isBlack = ($playerColor === 'black');
            $game = ChessGame::createGame([
                'white_user_id'     => $isBlack ? null : $userId,
                'black_user_id'     => $isBlack ? $userId : null,
                'school_id'         => $schoolId,
                'game_type'         => 'bot',
                'bot_difficulty'    => $botLevel,
                'bot_rating_target' => $targetRating,
                'white_rating'      => $isBlack ? $targetRating : (int)$rating['current_rating'],
                'black_rating'      => $isBlack ? (int)$rating['current_rating'] : $targetRating,
            ]);

            Helper::json([
                'success' => true,
                'game'    => $game,
            ]);
            break;

        case 'start_promotion':
            $rating = ChessRating::getOrCreate($userId, $schoolId);
            if (empty($rating['in_promotion_battle'])) {
                Helper::json(['success' => false, 'error' => 'No promotion battle unlocked yet.'], 400);
            }
            $tier = $rating['tier'];
            $tierMax = ChessRating::TIERS[$tier]['max'];
            $targetRating = $tierMax + 100; // Face next level benchmark

            $isBlack = ($playerColor === 'black');
            $game = ChessGame::createGame([
                'white_user_id'     => $isBlack ? null : $userId,
                'black_user_id'     => $isBlack ? $userId : null,
                'school_id'         => $schoolId,
                'game_type'         => 'promotion',
                'bot_difficulty'    => 6,
                'bot_rating_target' => $targetRating,
                'white_rating'      => $isBlack ? $targetRating : (int)$rating['current_rating'],
                'black_rating'      => $isBlack ? (int)$rating['current_rating'] : $targetRating,
            ]);

            Helper::json([
                'success' => true,
                'game'    => $game,
            ]);
            break;

        case 'save_move':
            $gameId = (int)($_POST['game_id'] ?? 0);
            $fen = trim($_POST['fen'] ?? '');
            $pgn = trim($_POST['pgn'] ?? '');
            $movesCount = (int)($_POST['moves_count'] ?? 0);

            if ($gameId <= 0 || !$fen) {
                Helper::json(['success' => false, 'error' => 'Invalid parameters'], 400);
            }

            $loadedGame = ChessGame::getGame($gameId);
            if (!$loadedGame || ((int)($loadedGame['white_user_id'] ?? 0) !== $userId && (int)($loadedGame['black_user_id'] ?? 0) !== $userId)) {
                Helper::json(['success' => false, 'error' => 'Forbidden: You are not a player in this match.'], 403);
            }

            ChessGame::updateBoardState($gameId, $fen, $pgn, $movesCount);
            Helper::json(['success' => true]);
            break;

        case 'finish_game':
            $gameId = (int)($_POST['game_id'] ?? 0);
            $result = (string)($_POST['result'] ?? '');
            $termination = trim($_POST['termination'] ?? 'Checkmate');
            $accuracy = isset($_POST['accuracy']) && $_POST['accuracy'] !== '' ? max(0.0, min(100.0, (float)$_POST['accuracy'])) : null;

            if ($gameId <= 0 || !in_array($result, ['1-0', '0-1', '1/2-1/2'], true)) {
                Helper::json(['success' => false, 'error' => 'Invalid game ID or result'], 400);
            }

            $loadedGame = ChessGame::getGame($gameId);
            if (!$loadedGame || ((int)($loadedGame['white_user_id'] ?? 0) !== $userId && (int)($loadedGame['black_user_id'] ?? 0) !== $userId)) {
                Helper::json(['success' => false, 'error' => 'Forbidden: You are not a player in this match.'], 403);
            }
            $isBlack = ((int)($loadedGame['black_user_id'] ?? 0) === $userId && (int)($loadedGame['white_user_id'] ?? 0) !== $userId);
            $winnerId = null;
            if ($result === '1-0') {
                $winnerId = !empty($loadedGame['white_user_id']) ? (int)$loadedGame['white_user_id'] : null;
            } elseif ($result === '0-1') {
                $winnerId = !empty($loadedGame['black_user_id']) ? (int)$loadedGame['black_user_id'] : null;
            }

            try {
                $updatedGame = ChessGame::finishGame(
                    $gameId,
                    $result,
                    $termination,
                    $winnerId,
                    $isBlack ? null : $accuracy,
                    $isBlack ? $accuracy : null,
                    $userId
                );
            } catch (\InvalidArgumentException $e) {
                Helper::json(['success' => false, 'error' => $e->getMessage()], 400);
            }

            // Fetch updated rating row
            $updatedRating = ChessRating::getOrCreate($userId, $schoolId);

            Helper::json([
                'success' => true,
                'game'    => $updatedGame,
                'rating'  => $updatedRating,
            ]);
            break;

        case 'get_stats':
            $rating = ChessRating::getOrCreate($userId, $schoolId);
            $recentGames = ChessGame::getStudentGames($userId, 10);
            $leaderboard = ChessGame::getSchoolLeaderboard($schoolId, 10);

            Helper::json([
                'success'      => true,
                'rating'       => $rating,
                'recent_games' => $recentGames,
                'leaderboard'  => $leaderboard,
            ]);
            break;

        default:
            Helper::json(['success' => false, 'error' => 'Invalid action'], 400);
    }
} catch (\Throwable $e) {
    Helper::json(['success' => false, 'error' => $e->getMessage()], 500);
}
