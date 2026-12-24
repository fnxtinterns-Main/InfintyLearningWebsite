-- Razorpay Payment Transactions Table
CREATE TABLE IF NOT EXISTS `payment_transactions` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `fee_id` bigint(20) UNSIGNED DEFAULT NULL,
  `course_id` bigint(20) UNSIGNED DEFAULT NULL,
  `gateway` varchar(30) NOT NULL DEFAULT 'razorpay',
  `order_id` varchar(100) NOT NULL,
  `payment_id` varchar(100) DEFAULT NULL,
  `signature` varchar(255) DEFAULT NULL,
  `amount` decimal(10,2) NOT NULL,
  `currency` varchar(10) NOT NULL DEFAULT 'INR',
  `status` enum('created','authorized','captured','failed','refunded') NOT NULL DEFAULT 'created',
  `receipt` varchar(100) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `raw_response` text DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_pt_order` (`order_id`),
  KEY `idx_pt_payment` (`payment_id`),
  KEY `idx_pt_user` (`user_id`),
  KEY `idx_pt_fee` (`fee_id`),
  KEY `idx_pt_course` (`course_id`),
  KEY `idx_pt_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Add negative_marks column to question_bank if missing
ALTER TABLE `question_bank` ADD COLUMN IF NOT EXISTS `negative_marks` decimal(4,1) NOT NULL DEFAULT 0.0 AFTER `marks`;
ALTER TABLE `question_bank` ADD COLUMN IF NOT EXISTS `image_url` varchar(255) DEFAULT NULL AFTER `options_json`;

-- Ensure Subject Quiz-Wiz & General Knowledge exists
INSERT INTO `subjects` (`name`, `slug`, `icon`, `color`)
SELECT 'Quiz-Wiz & General Knowledge', 'quiz-wiz', '⚡', '#F59E0B'
WHERE NOT EXISTS (SELECT 1 FROM `subjects` WHERE `slug` = 'quiz-wiz' OR `name` LIKE '%Quiz-Wiz%');

-- Seed the 10 Quiz-Wiz Questions
-- We pick subject_id from slug 'quiz-wiz' (fallback to 9 or 1) and teacher_user_id from first available teacher or 1
SET @subId := (SELECT id FROM subjects WHERE slug = 'quiz-wiz' LIMIT 1);
SET @tchId := COALESCE((SELECT id FROM users WHERE role = 'teacher' LIMIT 1), (SELECT id FROM users WHERE role = 'admin' LIMIT 1), 1);
SET @schId := (SELECT school_id FROM users WHERE id = @tchId);

-- Q1: Octopus
INSERT INTO `question_bank` 
(`uuid`, `teacher_user_id`, `school_id`, `subject_id`, `class_level`, `question_text`, `question_type`, `options_json`, `image_url`, `correct_answer`, `explanation`, `marks`, `negative_marks`, `difficulty`)
VALUES
(UUID(), @tchId, @schId, @subId, 'Class 8', 'Which animal has 3 hearts?', 'mcq', 
 '["Shark","Snake","Octopus","Elephant"]', NULL, 'Octopus', 'Octopus has 3 hearts, 2 pump to gills, 1 to body.', 5.0, 1.0, 'medium');

-- Q2: Bee Hummingbird
INSERT INTO `question_bank` 
(`uuid`, `teacher_user_id`, `school_id`, `subject_id`, `class_level`, `question_text`, `question_type`, `options_json`, `image_url`, `correct_answer`, `explanation`, `marks`, `negative_marks`, `difficulty`)
VALUES
(UUID(), @tchId, @schId, @subId, 'Class 8', 'World\'s smallest bird?', 'mcq', 
 '["Sparrow","Parrot","Pigeon","Bee Hummingbird Cuba"]', '/uploads/questions/quizwiz/qw_bee_hummingbird.jpg', 'Bee Hummingbird Cuba', 'Bee Hummingbird Cuba 5cm smallest bird, 1.8g.', 5.0, 1.0, 'medium');

-- Q3: Nepal Flag
INSERT INTO `question_bank` 
(`uuid`, `teacher_user_id`, `school_id`, `subject_id`, `class_level`, `question_text`, `question_type`, `options_json`, `image_url`, `correct_answer`, `explanation`, `marks`, `negative_marks`, `difficulty`)
VALUES
(UUID(), @tchId, @schId, @subId, 'Class 8', 'Which is the only country flag that is NOT rectangle?', 'mcq', 
 '["Nepal","Bhutan","India","Japan"]', NULL, 'Nepal', 'Nepal flag only non-quadrilateral triangle shape.', 5.0, 1.0, 'medium');

-- Q4: Gobi Desert
INSERT INTO `question_bank` 
(`uuid`, `teacher_user_id`, `school_id`, `subject_id`, `class_level`, `question_text`, `question_type`, `options_json`, `image_url`, `correct_answer`, `explanation`, `marks`, `negative_marks`, `difficulty`)
VALUES
(UUID(), @tchId, @schId, @subId, 'Class 8', 'Largest desert in Asia?', 'mcq', 
 '["Gobi Desert","Sahara","Arabian Desert","Thar Desert"]', '/uploads/questions/quizwiz/qw_gobi_asia_desert.jpg', 'Gobi Desert', 'Gobi Asia largest, Sahara world largest hot desert.', 5.0, 1.0, 'medium');

-- Q5: Roald Amundsen
INSERT INTO `question_bank` 
(`uuid`, `teacher_user_id`, `school_id`, `subject_id`, `class_level`, `question_text`, `question_type`, `options_json`, `image_url`, `correct_answer`, `explanation`, `marks`, `negative_marks`, `difficulty`)
VALUES
(UUID(), @tchId, @schId, @subId, 'Class 8', 'First person to reach South Pole 1911?', 'mcq', 
 '["Edmund Hillary","Roald Amundsen Norway","Shackleton","Robert Scott"]', NULL, 'Roald Amundsen Norway', 'Amundsen Norway 14 Dec 1911 first South Pole, Scott second.', 5.0, 1.0, 'hard');

-- Q6: Kumbhalgarh Wall
INSERT INTO `question_bank` 
(`uuid`, `teacher_user_id`, `school_id`, `subject_id`, `class_level`, `question_text`, `question_type`, `options_json`, `image_url`, `correct_answer`, `explanation`, `marks`, `negative_marks`, `difficulty`)
VALUES
(UUID(), @tchId, @schId, @subId, 'Class 8', 'Second longest wall in world after Great Wall of China?', 'mcq', 
 '["Berlin Wall","Kumbhalgarh Wall Rajasthan","Hadrian Wall","Kumbhalgarh is in India"]', '/uploads/questions/quizwiz/qw_kumbhalgarh_wall.jpg', 'Kumbhalgarh Wall Rajasthan', 'Kumbhalgarh Wall 36km second longest wall, called Great Wall of India.', 5.0, 1.0, 'medium');

-- Q7: Bat
INSERT INTO `question_bank` 
(`uuid`, `teacher_user_id`, `school_id`, `subject_id`, `class_level`, `question_text`, `question_type`, `options_json`, `image_url`, `correct_answer`, `explanation`, `marks`, `negative_marks`, `difficulty`)
VALUES
(UUID(), @tchId, @schId, @subId, 'Class 8', 'Only mammal that can fly?', 'mcq', 
 '["Bird not mammal","Sugar Glider","Flying Squirrel glides only","Bat"]', NULL, 'Bat', 'Bat only true flying mammal, flying squirrel only glides.', 5.0, 1.0, 'easy');

-- Q8: Antarctica
INSERT INTO `question_bank` 
(`uuid`, `teacher_user_id`, `school_id`, `subject_id`, `class_level`, `question_text`, `question_type`, `options_json`, `image_url`, `correct_answer`, `explanation`, `marks`, `negative_marks`, `difficulty`)
VALUES
(UUID(), @tchId, @schId, @subId, 'Class 8', 'Which continent has no reptiles?', 'mcq', 
 '["Africa","Asia","Antarctica","Australia"]', NULL, 'Antarctica', 'Antarctica no reptiles due to extreme cold.', 5.0, 1.0, 'medium');

-- Q9: C Rajagopalachari
INSERT INTO `question_bank` 
(`uuid`, `teacher_user_id`, `school_id`, `subject_id`, `class_level`, `question_text`, `question_type`, `options_json`, `image_url`, `correct_answer`, `explanation`, `marks`, `negative_marks`, `difficulty`)
VALUES
(UUID(), @tchId, @schId, @subId, 'Class 8', 'Who was the first Indian to win Bharat Ratna after independence?', 'mcq', 
 '["C Rajagopalachari","Ambedkar","Patel","Nehru"]', NULL, 'C Rajagopalachari', '1954 first Bharat Ratna to C Rajagopalachari, Sarvepalli Radhakrishnan, CV Raman.', 5.0, 1.0, 'hard');

-- Q10: Gombeyatta
INSERT INTO `question_bank` 
(`uuid`, `teacher_user_id`, `school_id`, `subject_id`, `class_level`, `question_text`, `question_type`, `options_json`, `image_url`, `correct_answer`, `explanation`, `marks`, `negative_marks`, `difficulty`)
VALUES
(UUID(), @tchId, @schId, @subId, 'Class 8', 'Which traditional puppetry is from Karnataka?', 'mcq', 
 '["Kathputli","Bommalattam","Gombeyatta","Putul Nach"]', '/uploads/questions/quizwiz/qw_gombeyatta_puppetry.jpg', 'Gombeyatta', 'Gombeyatta Karnataka string puppetry, Kathputli Rajasthan, Bommalattam Tamil Nadu.', 5.0, 1.0, 'medium');
