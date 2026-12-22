<?php

return [
    'header_missing' => 'Falta el encabezado X-Tenant: abre el CRM desde el subdominio de tu empresa.',
    'not_found' => 'La empresa no existe.',
    'not_a_member' => 'No perteneces a esta empresa.',
    'suspended' => 'La cuenta de esta empresa está suspendida.',
    'already_member' => 'Esta persona ya pertenece a la empresa.',
    'user_quota_reached' => 'El plan permite hasta :limit usuarios.',
    'last_owner' => 'La empresa debe tener al menos un propietario.',
    'new_user_requires_name_and_password' => 'La persona no tiene cuenta: indica nombre y contraseña para crearla.',
    'email_domain_not_allowed' => 'Esta empresa solo permite usuarios con correo :domains.',
    'email_domain_blocked' => 'Esta empresa solo permite el acceso con correo :domains.',
    'custom_domain_invalid' => 'Escribe un dominio válido, como crm.empresa.com, que no sea de :root.',
    'custom_domain_taken' => 'Ese dominio ya está configurado en otra empresa.',
    'custom_domain_not_verified' => 'Aún no encontramos el registro DNS de :domain. Crea un CNAME hacia :target (hoy apunta a: :found) o el registro TXT indicado, y vuelve a verificar. El DNS puede tardar unos minutos en propagarse.',
    'custom_domain_nothing' => 'ningún CNAME',
    'custom_domain_unknown' => 'Este dominio no está asociado a ninguna empresa.',
    'brand_color_invalid' => 'Elige un color válido, como #1c4bb0.',
    'brand_logo_type' => 'El logo debe ser una imagen PNG, JPG o WebP.',
    'brand_logo_size' => 'El logo puede pesar hasta 1 MB.',
    'brand_logo_dimensions' => 'El logo debe medir entre 32 y 4000 píxeles por lado.',
    'brand_logo_not_saved' => 'No se pudo guardar el logo. Intenta de nuevo.',
];
