<?php
/*
 * Xiuno BBS CLI 公共邮件发送（供 healthcheck / error_digest 等复用）
 * 需先定义常量 APP_PATH；使用站点 conf/smtp.conf.php 与 vendor/autoload.php。
 * 成功返回 true；失败返回 false 并写入 $err。
 */
if(!defined('APP_PATH')) { fwrite(STDERR, "APP_PATH 未定义\n"); exit(1); }

if(!function_exists('tools_send_mail')) {
	function tools_send_mail($subject, $body, &$err = '') {
		$autoload = APP_PATH . 'vendor/autoload.php';
		$smtpfile = APP_PATH . 'conf/smtp.conf.php';
		if(!is_file($autoload) || !is_file($smtpfile)) { $err = '缺少 autoload 或 smtp 配置'; return false; }
		require_once $autoload;
		$smtplist = include $smtpfile;
		$smtp = (is_array($smtplist) && isset($smtplist[0])) ? $smtplist[0] : $smtplist;
		if(!is_array($smtp) || empty($smtp['email'])) { $err = 'smtp 配置无效'; return false; }
		try {
			$mail = new PHPMailer\PHPMailer\PHPMailer(true);
			$mail->isSMTP();
			$mail->CharSet = 'UTF-8';
			$mail->Encoding = 'base64';
			$mail->Timeout = 8;
			$host = preg_replace('#^(ssl|tls)://#i', '', $smtp['host']);
			$mail->Host = $host;
			$mail->Port = intval($smtp['port']);
			$mail->SMTPAuth = true;
			$mail->Username = $smtp['user'];
			$mail->Password = $smtp['pass'];
			if(stripos($smtp['host'], 'ssl://') === 0) $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
			elseif(stripos($smtp['host'], 'tls://') === 0) $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
			elseif(intval($smtp['port']) === 465) $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
			$mail->setFrom($smtp['email'], defined('MAIL_FROM_NAME') ? MAIL_FROM_NAME : 'Xiuno BBS');
			$mail->addAddress($smtp['email']);
			$mail->isHTML(true);
			$mail->Subject = $subject;
			$mail->msgHTML($body);
			$mail->send();
			return true;
		} catch (Throwable $e) {
			$err = $e->getMessage();
			return false;
		}
	}
}
