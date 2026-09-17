<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            'Voz Masculina',
            'Voz Feminina',
            'Voz Monstruosa',
            'Voz Robotica',
            'Voz Calma',
            'Voz de IA',
        ];

        foreach ($categories as $name) {
            Category::firstOrCreate(['name' => $name]);
        }
    }
}
