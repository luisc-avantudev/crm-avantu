<?php

return [
    'header_missing' => 'Missing X-Tenant header: open the CRM from your company subdomain.',
    'not_found' => 'The company does not exist.',
    'not_a_member' => 'You do not belong to this company.',
    'suspended' => 'This company account is suspended.',
    'already_member' => 'This person already belongs to the company.',
    'user_quota_reached' => 'The plan allows up to :limit users.',
    'last_owner' => 'The company must keep at least one owner.',
    'new_user_requires_name_and_password' => 'This person has no account yet: provide a name and a password to create it.',
    'email_domain_not_allowed' => 'This company only allows users with a :domains email.',
    'email_domain_blocked' => 'This company only allows access with a :domains email.',
    'custom_domain_invalid' => 'Enter a valid domain, such as crm.company.com, that is not under :root.',
    'custom_domain_taken' => 'That domain is already set on another company.',
    'custom_domain_not_verified' => 'The DNS record for :domain was not found yet. Create a CNAME to :target (it now points to: :found) or the TXT record shown, then verify again. DNS can take a few minutes to propagate.',
    'custom_domain_nothing' => 'no CNAME',
    'custom_domain_unknown' => 'This domain is not linked to any company.',
    'brand_color_invalid' => 'Choose a valid color, such as #1c4bb0.',
    'brand_logo_type' => 'The logo must be a PNG, JPG or WebP image.',
    'brand_logo_size' => 'The logo can be up to 1 MB.',
    'brand_logo_dimensions' => 'The logo must be between 32 and 4000 pixels per side.',
    'brand_logo_not_saved' => 'The logo could not be saved. Try again.',
];
