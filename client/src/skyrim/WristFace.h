#pragma once

#ifndef NOMINMAX
#define NOMINMAX
#endif
#include <algorithm>
#include <Windows.h>
#include <objidl.h>
#include <gdiplus.h>
#include <string>
#include <vector>

namespace chim {
    // Fixed-size transparent texture shared by both wrists. All drawing stays on the game thread.
    struct WristFace {
        static constexpr int WIDTH = 512;
        static constexpr int HEIGHT = 352;
        std::string state;
        std::string listener;
        int level = 0;
        bool online = false;
        std::wstring caption = L"S P E A K I N G   T O";
        bool operator==(const WristFace&) const = default;

        // Return straight RGBA pixels for the compositor. Never retain a device context.
        std::vector<unsigned char> draw() const {
            using namespace Gdiplus;
            using Color = Gdiplus::Color;
            Bitmap bitmap(WIDTH, HEIGHT, PixelFormat32bppARGB);
            {
                Graphics canvas(&bitmap);
                canvas.SetSmoothingMode(SmoothingModeAntiAlias);
                canvas.SetTextRenderingHint(TextRenderingHintAntiAliasGridFit);
                canvas.Clear(Color(0, 0, 0, 0));
                const Color gold(231, 195, 134), ivory(248, 240, 215), jade(105, 224, 198), amber(247, 157, 92);
                const Point rim[] = {{4, 40}, {40, 4}, {472, 4}, {508, 40}, {508, 312}, {472, 348}, {40, 348}, {4, 312}};
                LinearGradientBrush enamel(Point(0, 0), Point(0, HEIGHT), Color(248, 29, 44, 46), Color(251, 10, 19, 24));
                canvas.FillPolygon(&enamel, rim, 8);
                Pen bronze(Color(111, 74, 44), 8), edge(gold, 2);
                canvas.DrawPolygon(&bronze, rim, 8);
                canvas.DrawPolygon(&edge, rim, 8);
                SolidBrush metal(gold), active(online ? jade : amber), dim(Color(56, 76, 77));
                for (int x : {32, 480}) {
                    const Point jewel[] = {{x, 38}, {x + 7, 48}, {x, 58}, {x - 7, 48}};
                    canvas.FillPolygon(&metal, jewel, 4);
                }
                canvas.DrawLine(&edge, 46, 48, 168, 48);
                canvas.DrawLine(&edge, 344, 48, 466, 48);
                canvas.DrawLine(&edge, 44, 274, 468, 274);
                const auto label = [&](const std::wstring& value, int y, float size, Color color, bool serif = false) {
                    Font font(serif ? L"Georgia" : L"Segoe UI", size, FontStyleRegular, UnitPixel);
                    SolidBrush ink(color);
                    StringFormat format;
                    format.SetAlignment(StringAlignmentCenter);
                    format.SetFormatFlags(StringFormatFlagsNoWrap);
                    format.SetTrimming(StringTrimmingEllipsisCharacter);
                    canvas.DrawString(value.c_str(), -1, &font, RectF(25, float(y), 462, size * 1.6f), &format, &ink);
                };
                const auto wide = [](const std::string& value) {
                    wchar_t buffer[256]{};
                    MultiByteToWideChar(CP_UTF8, 0, value.data(), int((std::min)(value.size(), size_t(255))), buffer, 255);
                    return std::wstring(buffer);
                };
                label(L"C H I M", 28, 32, gold, true);
                label(wide(state), 70, 42, online ? jade : amber);
                label(caption, 133, 18, gold);
                label(wide(listener), 157, 43, ivory, true);
                for (int i = 0; i < 24; ++i) {
                    const int h = 10 + (i % 4) * 5;
                    canvas.FillRectangle(i < level ? &active : &dim, 78 + 15 * i, 240 - h / 2, 11, h);
                }
                canvas.FillEllipse(&active, 151, 303, 12, 12);
                label(online ? L"    Server online" : L"    Disconnected", 289, 27, ivory);
            }
            std::vector<unsigned char> pixels(WIDTH * HEIGHT * 4);
            BitmapData data{};
            const Rect area(0, 0, WIDTH, HEIGHT);
            if (bitmap.LockBits(&area, ImageLockModeRead, PixelFormat32bppARGB, &data) != Ok) {
                return {};
            }
            for (int y = 0; y < HEIGHT; ++y) {
                auto* row = static_cast<unsigned char*>(data.Scan0) + y * data.Stride;
                auto* dest = pixels.data() + y * WIDTH * 4;
                for (int i = 0; i < WIDTH * 4; i += 4) {
                    dest[i] = row[i + 2];
                    dest[i + 1] = row[i + 1];
                    dest[i + 2] = row[i];
                    dest[i + 3] = row[i + 3];
                }
            }
            bitmap.UnlockBits(&data);
            return pixels;
        }
    };
}
