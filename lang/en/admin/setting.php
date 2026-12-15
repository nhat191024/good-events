<?php

return [
    'payos_webhook' => [
        'navigation_label' => 'PayOS webhook',
        'title' => 'PayOS webhook settings',
        'section_title' => 'Payment webhook',
        'section_description' => 'Configure the endpoint that receives payment notifications directly from PayOS.',
        'webhook_url' => 'Webhook URL',
        'webhook_url_helper' => 'When the URL changes, PayOS will verify and update it before the setting is saved.',
        'confirmation_failed' => 'Could not update the PayOS webhook',
    ],
    'vat' => [
        'navigation_label' => 'VAT fee',
        'title' => 'VAT fee settings',
        'section_title' => 'VAT on the platform fee',
        'section_description' => 'VAT is calculated on the platform fee and added to the amount deducted from the partner wallet when an order is completed.',
        'percentage' => 'VAT percentage',
        'percentage_helper' => 'Enter 0 to charge no VAT. Only Super Admins can view and edit this.',
    ],
    'app' => 'System',
    'app_settings' => 'Settings related to the system',

    'banner' => 'Banner',
    'banner_settings' => 'Settings related to the banner',

    'partner' => 'Partner',
    'partner_settings' => 'Settings related to the partner',

    'notifications' => [
        'navigation_label' => 'App notifications',
        'title' => 'App notifications',
        'sections' => [
            'partner' => 'Partner notifications',
            'customer' => 'Customer notifications',
        ],
        'fields' => [
            'enabled' => 'Enable notification',
            'type' => 'Notification type',
            'notification_image' => 'Notification image',
            'title' => 'Title',
            'content' => 'Content',
            'image' => 'Image',
        ],
        'types' => [
            'image_only' => 'Image only',
            'text_only' => 'Text only',
            'text_and_image' => 'Text and image notification',
        ],
    ],

    'saved' => 'Settings have been saved successfully!',

    'sections' => [
        'titles' => [
            'general' => 'General Settings',
            'titles' => 'Page Titles',
            'contact' => 'Contact Information',
            'socials' => 'Social Media',
            'zalo' => 'Zalo API Settings',
        ],

        'descriptions' => [
            'general' => 'Configure general settings for the application',
            'titles' => 'Configure titles for category pages',
            'contact' => 'Information displayed in the footer or contact page',
            'socials' => 'Links to social media pages',
            'zalo' => "Configuration needed to integrate with external services - Don't change if you don't know what you are doing!!",
        ],
    ],

    'banners' => [
        'partner' => 'Partner',
        'mobile_partner' => 'Partner (Mobile)',
        'design' => 'Design',
        'mobile_design' => 'Design (Mobile)',
        'rental' => 'Rental Supplies',
        'mobile_rental' => 'Rental Supplies (Mobile)',
    ],

    'fields' => [
        'title' => 'Application Title',
        'description' => 'Application Description',
        'name' => 'Application Name',
        'logo' => 'Application Logo',
        'favicon' => 'Favicon',
        'zalo_token' => 'Zalo Access Token',
        'zalo_refresh_token' => 'Zalo Refresh Token',
        'zalo_app_secret' => 'Zalo App Secret',
        'zalo_app_id' => 'Zalo App ID',
        'zalo_admin_phone' => 'Admin Phone Number to receive messages during testing',
        'zalo_otp_template_id' => 'Zalo OTP Message Template ID',

        'titles' => [
            'partner' => 'Partner Page Title',
            'design' => 'Design Page Title',
            'rental' => 'Rental Supplies Page Title',
        ],

        'banners' => [
            'partner' => 'Partner Banners',
            'mobile_partner' => 'Partner Banners (Mobile)',
            'design' => 'Design Banners',
            'mobile_design' => 'Design Banners (Mobile)',
            'rental' => 'Rental Supplies Banners',
            'mobile_rental' => 'Rental Supplies Banners (Mobile)',

            'helper_text' => 'Upload banner images to display on the respective pages.',
        ],

        'contact_hotline' => 'Contact Hotline',
        'contact_email' => 'Contact Email',

        'socials' => [
            'facebook' => 'Facebook Link',
            'facebook_group' => 'Facebook Group Link',
            'zalo' => 'Zalo Link',
            'youtube' => 'Youtube Link',
            'tiktok' => 'Tiktok Link',
            'instagram' => 'Instagram Link',
        ],

        'minimum_balance' => 'Minimum Balance',
        'fee_percentage' => 'Fee Percentage',
        'default_balance' => 'Default Balance',
    ],

    'placeholders' => [
        'default_balance' => 'Default balance for new partners',
    ],
];
