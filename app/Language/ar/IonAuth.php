<?php
/**
 * Name:  Ion Auth Lang - Arabic
 *
 * Author: Emad Elsaid
 * 		  blazeeboy@gmail.com
 *
 * Location: http://github.com/benedmunds/ion_auth/
 *
 * Created:  30.08.2010
 *
 * Description:  Arabic language file for Ion Auth messages and errors
 *
 */

 return [
	// Account Creation
	'account_creation_successful'            => 'تم انشاء حسابك بنجاح',
	'account_creation_unsuccessful'          => 'حدث خطأ اثناء انشاء حسابك لدينا',
	'account_creation_duplicate_email' 	    => 'هذا البريد الإلكترونى تم استخدامه من قبل او غير صحيح',
	'account_creation_duplicate_identity'    => 'اسم المستخدم تم التسجيل به من قبل او غير صحيح',
	'account_creation_missing_defaultGroup' => 'لم تُحدّد المجموعة الافتراضية.',
	'account_creation_invalid_defaultGroup' => 'اسم المجموعة الافتراضية غير صالح.',

	// Password
	'password_change_successful'   => 'تم تغيير كلمة السر',
	'password_change_unsuccessful' => 'لا يمكن تغيير كلمة السر',
	'forgot_password_successful'   => 'تم ارسال بريد لإستعادة كلمة السر',
	'forgot_password_unsuccessful' => 'لا يمكن استعادة كلمة السر',

	// Activation
	'activate_successful'            => 'تم تفعيل حسابك',
	'activate_unsuccessful'          => 'لا يمكن تفعيل حسابك',
	'deactivate_successful'          => 'تم إيقاف حسابك',
	'deactivate_unsuccessful'        => 'لا يمكن إيقاف حسابك',
	'activation_email_successful'    => 'تم إرسال بريد التفعيل',
	'activation_email_unsuccessful'  => 'لا يمكن ارسال بريد التفعيل',
	'deactivate_current_user_unsuccessful'=> 'لا يمكنك تعطيل حسابك بنفسك.',

	'empty_identity' => 'تعذّر إكمال الطلب. حاول مرة أخرى.',
    'unregistered_identity' => 'لا يوجد حساب بهذا البريد الإلكتروني. أنشئ حسابًا أولًا.',
    'already_activated_identity' => 'الحساب مفعّل بالفعل. يمكنك تسجيل الدخول.',

    // Login / Logout
	'login_successful'             => 'تم تسجيل الدخول بنجاح',
	'login_unsuccessful'           => 'معلومات الدخول غير صحيحة',
	'login_unsuccessful_not_active'=> 'هذا الحساب غير نشط.',
	'login_timeout'                => 'توقف تسجيل الدخول مؤقتًا. حاول مرة أخرى لاحقًا.',
	'logout_successful'            => 'تم تسجيل خروجك',

	// Account Changes
	'update_successful' 		 	 => 'تم تعديل معلومات حسابك',
	'update_unsuccessful' 		 	 => 'لا يمكن تعديل معلومات الحساب',
	'delete_successful' 		 	 => 'تم إلغاء المستخدم',
	'clinic_delete_history_protected' => 'تم تعطيل الحذف النهائي للعيادة للحفاظ على سجلات المرضى والسجلات السريرية والمالية وسجلات التدقيق. استخدم «تعليق العيادة» لتقييد الوصول. تبقى السجلات الحالية محفوظة.',
	'delete_disabled_label' => 'الحذف النهائي غير متاح',
	'delete_history_protected' => 'تم تعطيل الحذف النهائي للحساب للحفاظ على سجلات التدقيق والسجلات السريرية والمالية. استخدم «تعطيل المستخدم» لمنع الوصول. لا يؤدي ذلك إلى حذف السجلات الحالية أو تغييرها.',
	'delete_unsuccessful' 		 	 => 'لا يمكن إلغاء المستخدم',

	// Groups
	'group_creation_successful'  => 'تم إنشاء المجموعة.',
	'group_already_exists'       => 'اسم المجموعة مستخدم بالفعل.',
	'group_update_successful'    => 'تم تحديث بيانات المجموعة.',
	'group_delete_successful'    => 'تم حذف المجموعة.',
	'group_delete_unsuccessful' 	=> 'تعذر حذف المجموعة.',
	'group_delete_notallowed'    => 'لا يمكن حذف مجموعة المسؤولين.',
	'group_name_required' 		=> 'أدخل اسم المجموعة.',
	'group_name_admin_not_alter' => 'لا يمكن تغيير اسم مجموعة المسؤولين.',

	// Activation Email
	'emailActivation_subject'            => 'تفعيل الحساب',
	'emailActivate_heading'    => 'تفعيل حساب %s',
	'emailActivate_subheading' => 'استخدم الرابط التالي للمتابعة: %s.',
	'emailActivate_link'       => 'تفعيل حسابك',
	// Forgot Password Email
	'email_forgotten_password_subject'    => 'طلب إعادة تعيين كلمة المرور',
	'emailForgotPassword_heading'    => 'إعادة تعيين كلمة المرور لحساب %s',
	'emailForgotPassword_subheading' => 'استخدم الرابط التالي للمتابعة: %s.',
	'emailForgotPassword_link'       => 'إعادة تعيين كلمة المرور',
 ];
