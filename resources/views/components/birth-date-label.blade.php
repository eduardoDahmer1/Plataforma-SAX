{{ str_starts_with(strtolower(app()->getLocale()), 'pt') ? 'Data de nascimento' : (str_starts_with(strtolower(app()->getLocale()), 'en') ? 'Date of birth' : 'Fecha de nacimiento') }}
