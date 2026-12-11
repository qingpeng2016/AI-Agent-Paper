package ooxml

import (
	"bytes"
	"image"
	"image/color"
	"image/draw"
	"image/png"
	"math"
)

// ChartSeriesPoint represents one experiment group for native Go high-res PNG academic chart rendering.
type ChartSeriesPoint struct {
	Label string
	Mean  float64
	SD    float64
}

// RenderBarChartPNG draws a crisp publication-style bar chart with error bars directly in pure Go
// (zero external binaries/headless browsers required) for embedding into Word (.docx) word/media/.
func RenderBarChartPNG(points []ChartSeriesPoint) []byte {
	const W, H = 960, 520
	img := image.NewRGBA(image.Rect(0, 0, W, H))
	// Clean white academic canvas
	draw.Draw(img, img.Bounds(), &image.Uniform{color.RGBA{255, 255, 255, 255}}, image.Point{}, draw.Src)

	if len(points) == 0 {
		var out bytes.Buffer
		_ = png.Encode(&out, img)
		return out.Bytes()
	}

	const left, right, top, bottom = 95, 50, 50, 75
	plotW := W - left - right
	plotH := H - top - bottom

	maxVal := 0.0
	for _, p := range points {
		if v := p.Mean + p.SD; v > maxVal {
			maxVal = v
		}
	}
	if maxVal <= 0 {
		maxVal = 1.0
	}
	maxVal *= 1.18

	axisCol := color.RGBA{30, 27, 75, 255}
	gridCol := color.RGBA{226, 232, 240, 255}
	palette := []color.RGBA{
		{79, 70, 229, 255},  // Indigo 600
		{124, 58, 237, 255}, // Violet 600
		{14, 165, 233, 255}, // Sky 500
		{16, 185, 129, 255}, // Emerald 500
		{245, 158, 11, 255}, // Amber 500
		{239, 68, 68, 255},  // Red 500
	}

	// Horizontal dashed/light gridlines (5 steps)
	for g := 1; g <= 5; g++ {
		y := top + plotH - int(float64(plotH)*float64(g)/5.0)
		fillRect(img, left, y, left+plotW, y+1, gridCol)
	}

	// Y & X axes (2px crisp lines)
	fillRect(img, left-1, top, left+1, top+plotH, axisCol)
	fillRect(img, left, top+plotH-1, left+plotW, top+plotH+1, axisCol)

	n := len(points)
	slotW := float64(plotW) / float64(n)
	barW := int(math.Min(slotW*0.56, 110))
	if barW < 18 {
		barW = 18
	}

	for i, p := range points {
		cx := left + int((float64(i)+0.5)*slotW)
		barH := int(float64(plotH) * (math.Max(p.Mean, 0) / maxVal))
		x0 := cx - barW/2
		x1 := cx + barW/2
		y0 := top + plotH - barH
		y1 := top + plotH - 1
		col := palette[i%len(palette)]
		fillRect(img, x0, y0, x1, y1, col)

		// Top subtle highlight bar
		fillRect(img, x0, y0, x1, y0+3, color.RGBA{30, 27, 75, 255})

		// Error bar (±SD)
		if p.SD > 0 {
			sdPx := int(float64(plotH) * (p.SD / maxVal))
			eyTop := y0 - sdPx
			if eyTop < top {
				eyTop = top
			}
			eyBot := y0 + sdPx
			if eyBot > top+plotH-2 {
				eyBot = top + plotH - 2
			}
			fillRect(img, cx-1, eyTop, cx+2, eyBot, axisCol)
			fillRect(img, cx-12, eyTop, cx+13, eyTop+3, axisCol)
			fillRect(img, cx-12, eyBot-2, cx+13, eyBot+1, axisCol)
		}
	}

	var out bytes.Buffer
	_ = png.Encode(&out, img)
	return out.Bytes()
}

func fillRect(img *image.RGBA, x0, y0, x1, y1 int, col color.RGBA) {
	b := img.Bounds()
	if x0 < b.Min.X {
		x0 = b.Min.X
	}
	if y0 < b.Min.Y {
		y0 = b.Min.Y
	}
	if x1 > b.Max.X {
		x1 = b.Max.X
	}
	if y1 > b.Max.Y {
		y1 = b.Max.Y
	}
	for y := y0; y < y1; y++ {
		for x := x0; x < x1; x++ {
			img.SetRGBA(x, y, col)
		}
	}
}
