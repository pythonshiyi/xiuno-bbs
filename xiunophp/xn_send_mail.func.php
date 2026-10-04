<?php

/*
 * 邮件发送封装
 *
 * 历史版本捆绑了 PHPMailer 5.2.1（2012，已停止维护，含多处已知漏洞）。
 * 现已通过 Composer 管理并升级为官方 PHPMailer 7.x（vendor/phpmailer/phpmailer）。
 * 对外仍暴露 xn_send_mail()，签名与历史保持一致，调用方无需改动。
 *
 * 加载顺序：优先使用 Composer 自动加载；若未安装 vendor/，回退到内置副本
 * xiunophp/phpmailer/（兼容旧部署）。
 */

if(!class_exists('PHPMailer\\PHPMailer\\PHPMailer', FALSE)) {
	if(is_file(APP_PATH.'vendor/autoload.php')) {
		include_once APP_PATH.'vendor/autoload.php';
	} elseif(is_file(XIUNOPHP_PATH.'phpmailer/PHPMailer.php')) {
		include_once XIUNOPHP_PATH.'phpmailer/Exception.php';
		include_once XIUNOPHP_PATH.'phpmailer/PHPMailer.php';
		include_once XIUNOPHP_PATH.'phpmailer/SMTP.php';
	}
}

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// 解析 smtp 配置中的 host，识别 ssl:// / tls:// 前缀，返回 [host, secure]
function xn_smtp_parse_host($host) {
	$host = (string)$host;
	$secure = '';
	if(stripos($host, 'ssl://') === 0) {
		$secure = 'ssl';
		$host = substr($host, 6);
	} elseif(stripos($host, 'tls://') === 0) {
		$secure = 'tls';
		$host = substr($host, 6);
	}
	return array($host, $secure);
}

function xn_send_mail($smtp, $username, $email, $subject, $message, $charset = 'UTF-8') {

	$mail = new PHPMailer(TRUE); // 第二个参数 enable exceptions

	try {
		$mail->isSMTP();
		$mail->isHTML(TRUE);
		$mail->SMTPDebug = 0;
		$mail->SMTPAuth = TRUE;
		$mail->CharSet = $charset;
		$mail->Encoding = 'base64';
		$mail->Timeout = 5;
		$mail->Host = $smtp['host'];
		$mail->Port = intval($smtp['port']);
		$mail->Username = $smtp['user'];
		$mail->Password = $smtp['pass'];

		// host 形如 ssl://smtp.163.com 或 tls://... 时自动启用加密
		list($host, $secure) = xn_smtp_parse_host($smtp['host']);
		$mail->Host = $host;
		if($secure === 'ssl') {
			$mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS; // 'ssl'
		} elseif($secure === 'tls') {
			$mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS; // 'tls'
		} else {
			// 端口 465 通常为隐式 SSL，其余按明文/STARTTLS 处理
			if($mail->Port == 465) $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
		}
		// 允许自签名/本地环境的加密 SMTP；仍使用 STARTTLS/SMTPS 加密
		$mail->SMTPAutoTLS = TRUE;

		$mail->setFrom($smtp['email'], $username);
		$mail->addReplyTo($smtp['email'], $username);
		$mail->Subject = $subject;
		$mail->AltBody = strip_tags((string)$message);
		$mail->msgHTML(str_replace("\\", '', (string)$message));
		$mail->addAddress($email, $username);

		if(!$mail->send()) {
			return xn_error(-1, $mail->ErrorInfo);
		}
		return TRUE;
	} catch (Exception $e) {
		return xn_error(-1, $mail->ErrorInfo ? $mail->ErrorInfo : $e->getMessage());
	} catch (\Throwable $e) {
		return xn_error(-1, $e->getMessage());
	}
}

/*
$smtp = array('host'=>'ssl://smtp.sina.com', 'port'=>465, 'user'=>'axiuno@sina.com', 'pass'=>'xxxx', 'email'=>'axiuno@sina.com');
$username = 'zhangsan';
$email = 'axiuno@gmail.com';
$subject = 'test';
$message = 'test';
xn_send_mail($smtp, $username, $email, $subject, $message);
*/

?>
