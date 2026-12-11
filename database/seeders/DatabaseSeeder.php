<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $catalog = [
            'Shoes' => [
                'Classic Running Shoes' => 49.99, 'Canvas Low-Top Sneakers' => 39.99,
                'Leather Oxford Shoes' => 89.99, 'Suede Chelsea Boots' => 99.99,
                'Trail Hiking Boots' => 109.99, 'Slip-On Loafers' => 59.99,
                'High-Top Basketball Shoes' => 79.99, 'Casual White Sneakers' => 54.99,
                'Sport Training Shoes' => 64.99, 'Beach Flip Flops' => 14.99,
                'Comfort Sandals' => 24.99, 'Platform Sneakers' => 69.99,
                'Formal Derby Shoes' => 94.99, 'Waterproof Rain Boots' => 44.99,
                'Lightweight Walking Shoes' => 52.99, 'Retro Skate Shoes' => 57.99,
                'Ballet Flats' => 34.99, 'Winter Snow Boots' => 119.99,
                'Mesh Gym Shoes' => 47.99, 'Kids Velcro Sneakers' => 29.99,
            ],
            'Accessories' => [
                'Aviator Sunglasses' => 19.99, 'Leather Belt' => 24.99,
                'Minimalist Wrist Watch' => 59.99, 'Silver Chain Necklace' => 29.99,
                'Wool Winter Scarf' => 22.99, 'Knit Beanie Hat' => 14.99,
                'Baseball Cap' => 12.99, 'Leather Wallet' => 27.99,
                'Stainless Steel Bracelet' => 17.99, 'Pearl Stud Earrings' => 21.99,
                'Silk Hair Scarf' => 11.99, 'Leather Gloves' => 31.99,
                'Polarized Sunglasses' => 34.99, 'Slim Card Holder' => 15.99,
                'Watch Strap Replacement' => 18.99, 'Bucket Hat' => 16.99,
                'Phone Lanyard' => 9.99, 'Ring Set' => 19.99,
                'Classic Necktie' => 17.99, 'Key Holder' => 8.99,
            ],
            'Bags' => [
                'Canvas Backpack' => 39.99, 'Leather Messenger Bag' => 79.99,
                'Mini Crossbody Bag' => 34.99, 'Travel Duffel Bag' => 59.99,
                'Laptop Backpack' => 54.99, 'Everyday Tote Bag' => 24.99,
                'Waist Fanny Pack' => 19.99, 'Leather Handbag' => 89.99,
                'Mini Shoulder Bag' => 38.99, 'Gym Sports Bag' => 32.99,
                'School Backpack' => 36.99, 'Evening Clutch Bag' => 29.99,
                'Waterproof Dry Bag' => 21.99, 'Rolling Trolley Bag' => 99.99,
                'Bucket Bag' => 42.99, 'Drawstring Bag' => 9.99,
                'Camera Bag' => 49.99, 'Kids Mini Backpack' => 23.99,
                'Weekender Bag' => 69.99, 'Laptop Sleeve Bag' => 26.99,
            ],
            'Clothes' => [
                'Basic Cotton T-Shirt' => 12.99, 'Slim Fit Jeans' => 39.99,
                'Hooded Sweatshirt' => 34.99, 'Denim Jacket' => 59.99,
                'Linen Button Shirt' => 29.99, 'Summer Floral Dress' => 36.99,
                'Jogger Pants' => 27.99, 'Classic Polo Shirt' => 21.99,
                'Wool Sweater' => 44.99, 'Chino Shorts' => 24.99,
                'Puffer Jacket' => 79.99, 'Pleated Midi Skirt' => 28.99,
                'Track Jacket' => 38.99, 'Long Sleeve Tee' => 16.99,
                'Cargo Pants' => 37.99, 'Knit Cardigan' => 33.99,
                'Sports Leggings' => 22.99, 'Rain Windbreaker' => 41.99,
                'Pajama Set' => 26.99, 'Formal Blazer' => 69.99,
            ],
        ];

        foreach ($catalog as $categoryName => $products) {
            $categoryId = DB::table('categories')->insertGetId([
                'name' => $categoryName,
                'description' => "Best {$categoryName} collection",
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $i = 0;
            foreach ($products as $name => $price) {
                DB::table('products')->insert([
                    'name' => $name,
                    'description' => "{$name} - high quality and comfortable. Perfect for everyday use.",
                    'price' => $price,
                    'stock' => rand(10, 100),
                    'is_available' => 1,
                    'is_featured' => $i < 3 ? 1 : 0,
                    'category_id' => $categoryId,
                    'image' => 'https://picsum.photos/seed/' . Str::slug($name) . '/400/400',
                    'average_rating' => 0,
                    'reviews_count' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $i++;
            }
        }

        // ===== Promotions =====
        foreach ([1, 2, 3] as $n) {
            DB::table('promotions')->insert([
                'image' => "https://picsum.photos/seed/promo{$n}/800/400",
                'link_url' => null,
                'ends_at' => now()->addDays(30),
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // ===== Demo users (password: 12345678) =====
        $userIds = [];
        foreach (['Sokha', 'Dara', 'Vanna', 'Sreyneang', 'Bopha'] as $userName) {
            $userIds[] = DB::table('users')->insertGetId([
                'name' => $userName,
                'email' => strtolower($userName) . '@example.com',
                'password' => Hash::make('12345678'),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // ===== Reviews + rating =====
        $comments = [
            'Great quality, I love it!',
            'Good value for the price.',
            'Fits perfectly and looks nice.',
            'Fast delivery, will buy again.',
            'Nice product, as described.',
        ];

        foreach (DB::table('products')->pluck('id') as $productId) {
            if (rand(1, 100) > 60) {
                continue;
            }

            $reviewers = collect($userIds)->shuffle()->take(rand(1, count($userIds)));
            $sum = 0;

            foreach ($reviewers as $userId) {
                $rating = rand(3, 5);
                $sum += $rating;

                DB::table('reviews')->insert([
                    'product_id' => $productId,
                    'user_id' => $userId,
                    'rating' => $rating,
                    'comment' => $comments[array_rand($comments)],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            DB::table('products')->where('id', $productId)->update([
                'average_rating' => round($sum / $reviewers->count(), 1),
                'reviews_count' => $reviewers->count(),
            ]);
        }
    }
}