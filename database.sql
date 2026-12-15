CREATE DATABASE IF NOT EXISTS heartlink CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE heartlink;

CREATE TABLE users (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(80) NOT NULL,
 email VARCHAR(190) NOT NULL UNIQUE,
 password_hash VARCHAR(255) NOT NULL,
 date_of_birth DATE NOT NULL,
 gender VARCHAR(40) NOT NULL,
 role ENUM('member','admin') NOT NULL DEFAULT 'member',
 status ENUM('active','suspended','pending') NOT NULL DEFAULT 'active',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 INDEX(status), INDEX(created_at)
) ENGINE=InnoDB;

CREATE TABLE profiles (
 user_id BIGINT UNSIGNED PRIMARY KEY,
 headline VARCHAR(140) DEFAULT '',
 bio TEXT,
 location VARCHAR(120) DEFAULT '',
 interests VARCHAR(500) DEFAULT '',
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_profiles_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE ai_personalities (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 display_name VARCHAR(80) NOT NULL,
 bio VARCHAR(500) NOT NULL,
 interests VARCHAR(300) NOT NULL,
 active TINYINT(1) NOT NULL DEFAULT 1,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE ai_chats (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 personality_id BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_user_personality(user_id,personality_id),
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
 FOREIGN KEY(personality_id) REFERENCES ai_personalities(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE ai_messages (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 chat_id BIGINT UNSIGNED NOT NULL,
 sender_type ENUM('user','ai') NOT NULL,
 body TEXT NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(chat_id) REFERENCES ai_chats(id) ON DELETE CASCADE,
 INDEX(chat_id,id)
) ENGINE=InnoDB;

CREATE TABLE wallets (
 user_id BIGINT UNSIGNED PRIMARY KEY,
 coins INT UNSIGNED NOT NULL DEFAULT 0,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE gifts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(80) NOT NULL,
 coin_cost INT UNSIGNED NOT NULL,
 active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE gift_transactions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 sender_id BIGINT UNSIGNED NOT NULL,
 recipient_id BIGINT UNSIGNED NOT NULL,
 gift_id BIGINT UNSIGNED NOT NULL,
 coins_spent INT UNSIGNED NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(sender_id) REFERENCES users(id),
 FOREIGN KEY(recipient_id) REFERENCES users(id),
 FOREIGN KEY(gift_id) REFERENCES gifts(id)
) ENGINE=InnoDB;

CREATE TABLE subscriptions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 plan_code VARCHAR(40) NOT NULL,
 status ENUM('pending','active','cancelled','expired') NOT NULL DEFAULT 'pending',
 provider_reference VARCHAR(120) UNIQUE,
 starts_at DATETIME NULL,
 ends_at DATETIME NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE ad_campaigns (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 title VARCHAR(150) NOT NULL,
 image_url VARCHAR(500) DEFAULT NULL,
 target_url VARCHAR(500) DEFAULT NULL,
 status ENUM('draft','active','paused') NOT NULL DEFAULT 'draft',
 starts_at DATETIME NULL,
 ends_at DATETIME NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE reports (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 reporter_id BIGINT UNSIGNED NOT NULL,
 reported_user_id BIGINT UNSIGNED NOT NULL,
 reason VARCHAR(100) NOT NULL,
 details TEXT,
 status ENUM('open','reviewing','closed') NOT NULL DEFAULT 'open',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(reporter_id) REFERENCES users(id),
 FOREIGN KEY(reported_user_id) REFERENCES users(id)
) ENGINE=InnoDB;

INSERT INTO ai_personalities(display_name,bio,interests) VALUES
('The Romantic','A thoughtful AI companion who enjoys meaningful conversations and kind gestures.','books, music, meaningful conversations, travel'),
('The Funny One','A playful AI personality who loves light-hearted banter and clever jokes.','comedy, movies, games, food'),
('The Gentleman','A respectful AI conversation partner who values listening and thoughtful questions.','culture, cooking, sports, personal growth'),
('The Adventurer','An energetic AI personality who enjoys discussing new experiences and destinations.','travel, hiking, photography, music'),
('The Book Lover','A curious AI personality who enjoys discussing novels, authors and memorable characters.','books, poetry, libraries, films'),
('The Music Fan','A friendly AI personality who loves discovering music and talking about concerts.','music, concerts, dance, culture');

INSERT INTO gifts(name,coin_cost) VALUES
('Golden Rose',20),('Heart Balloon',35),('Starry Night',50),('Diamond Heart',100);

-- Create an administrator only after registration, then promote that account:
-- UPDATE users SET role='admin' WHERE email='your-admin-email@example.com';
-- Create each user's wallet at registration in production; add:
-- INSERT INTO wallets(user_id,coins) VALUES(new_user_id,100);
